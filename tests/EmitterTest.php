<?php

declare(strict_types=1);

namespace Solo\HttpEmitter\Tests;

use InvalidArgumentException;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Solo\HttpEmitter\Emitter;

final class EmitterTest extends TestCase
{
    protected function tearDown(): void
    {
        Sapi::$headers = [];
        Sapi::$headersSent = false;
        Sapi::$connectionStatus = CONNECTION_NORMAL;
    }

    public function testRejectsNonPositiveChunkSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Emitter(responseChunkSize: 0);
    }

    public function testSendsStatusLastAndAppendsCookiesAndRepeatedValues(): void
    {
        $response = new Response(201, [
            'Location' => '/new',
            'X-Value' => ['first', 'second'],
            'set-cookie' => ['a=1', 'b=2'],
            '123' => 'numeric',
        ], null, '1.0', 'Created here');

        (new Emitter())->emit($response);

        self::assertSame([
            ['Location: /new', true, 0],
            ['X-Value: first', true, 0],
            ['X-Value: second', false, 0],
            ['set-cookie: a=1', false, 0],
            ['set-cookie: b=2', false, 0],
            ['123: numeric', true, 0],
            ['HTTP/1.0 201 Created here', true, 201],
        ], Sapi::$headers);
    }

    public function testClearsQueuedFramingWithoutRemovingOtherHeaders(): void
    {
        Sapi::$headers = [
            ['Content-Length: 2', true, 0],
            ['Transfer-Encoding: chunked', true, 0],
            ['Set-Cookie: previous=1', false, 0],
        ];

        $this->expectOutputString('hello');
        (new Emitter())->emit(new Response(200, [], 'hello'));

        self::assertSame([
            ['Set-Cookie: previous=1', false, 0],
            ['HTTP/1.1 200 OK', true, 200],
        ], Sapi::$headers);
    }

    public function testHttp2ResponseUsesAValidTextStatusLine(): void
    {
        (new Emitter())->emit(new Response(201, [], null, '2', 'Created here'));

        self::assertSame([['HTTP/1.1 201 Created here', true, 201]], Sapi::$headers);
    }

    public function testRewindsAndLimitsBinaryBodyEvenAfterHeadersWereSent(): void
    {
        Sapi::$headersSent = true;
        $response = new Response(200, ['Content-Length' => '5'], "0\0abcde");
        $response->getBody()->seek(6);

        $this->expectOutputString("0\0abc");
        (new Emitter(responseChunkSize: 2))->emit($response);

        self::assertSame([], Sapi::$headers);
        self::assertSame(5, $response->getBody()->tell());
    }

    /** @return iterable<string, array{string|list<string>, ?string, string}> */
    public static function lengths(): iterable
    {
        yield 'leading zero' => ['003', '3', 'abc'];
        yield 'repeated' => [['3', '3'], '3', 'abc'];
        yield 'combined' => ['3, 3', '3', 'abc'];
        yield 'conflicting' => [['2', '3'], null, 'abcdef'];
        yield 'malformed' => ['3.5', null, 'abcdef'];
        yield 'negative' => ['-1', null, 'abcdef'];
        yield 'overflow' => [PHP_INT_MAX . '0', null, 'abcdef'];
        yield 'larger than the stream' => ['12', null, 'abcdef'];
    }

    /** @param string|list<string> $value */
    #[DataProvider('lengths')]
    public function testContentLengthMatchesTheReadLimit(string|array $value, ?string $length, string $body): void
    {
        $this->expectOutputString($body);
        (new Emitter())->emit(new Response(200, ['content-length' => $value], 'abcdef'));

        $expected = $length === null ? [] : [['content-length: ' . $length, true, 0]];
        $expected[] = ['HTTP/1.1 200 OK', true, 200];
        self::assertSame($expected, Sapi::$headers);
    }

    public function testZeroLengthSkipsTheStreamEntirely(): void
    {
        $response = new Response(200, ['Content-Length' => '0'], 'unused');
        $response->getBody()->seek(2);
        $emitter = new Emitter();

        self::assertTrue($emitter->isResponseEmpty($response));
        $this->expectOutputString('');
        $emitter->emit($response);
        self::assertSame(2, $response->getBody()->tell());
        self::assertSame(['Content-Length: 0', true, 0], Sapi::$headers[0]);
    }

    public function testTransferEncodingTakesPrecedenceOverContentLength(): void
    {
        $body = "3\r\nabc\r\n0\r\n\r\n";
        $response = new Response(200, ['Transfer-Encoding' => 'chunked', 'Content-Length' => '0'], $body);
        $emitter = new Emitter();

        self::assertFalse($emitter->isResponseEmpty($response));
        $this->expectOutputString($body);
        $emitter->emit($response);
        self::assertSame([
            ['Transfer-Encoding: chunked', true, 0],
            ['HTTP/1.1 200 OK', true, 200],
        ], Sapi::$headers);
    }

    /** @return iterable<array{int, ?int}> */
    public static function bodilessStatuses(): iterable
    {
        yield [100, null];
        yield [199, null];
        yield [204, null];
        yield [205, 0];
        yield [304, 6];
    }

    #[DataProvider('bodilessStatuses')]
    public function testBodilessStatusSkipsStreamAndKeepsOnlyAllowedLength(int $status, ?int $length): void
    {
        $response = new Response($status, ['Content-Length' => '6'], 'unused');
        $response->getBody()->seek(2);
        $emitter = new Emitter();

        self::assertTrue($emitter->isResponseEmpty($response));
        $this->expectOutputString('');
        $emitter->emit($response);
        self::assertSame(2, $response->getBody()->tell());
        self::assertSame(
            $length === null ? [] : [['Content-Length: ' . $length, true, 0]],
            array_slice(Sapi::$headers, 0, -1)
        );
    }

    #[BackupGlobals(true)]
    public function testHeadKeepsGetHeadersWithoutReadingTheBody(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $response = new Response(200, ['Content-Length' => '6'], 'unused');

        $this->expectOutputString('');
        (new Emitter())->emit($response);

        self::assertSame(0, $response->getBody()->tell());
        self::assertSame(['Content-Length: 6', true, 0], Sapi::$headers[0]);
    }

    #[BackupGlobals(true)]
    public function testSuccessfulConnectSendsNeitherBodyNorFramingHeaders(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'CONNECT';
        $response = new Response(200, ['Transfer-Encoding' => 'chunked', 'Content-Length' => '6'], 'unused');

        $this->expectOutputString('');
        (new Emitter())->emit($response);

        self::assertSame([['HTTP/1.1 200 OK', true, 200]], Sapi::$headers);
    }

    public function testCheckingEmptinessPreservesTheCursor(): void
    {
        $emitter = new Emitter();
        $response = new Response(200, [], 'abcdef');
        $response->getBody()->seek(3);

        self::assertFalse($emitter->isResponseEmpty($response));
        self::assertSame('def', $response->getBody()->getContents());
        self::assertTrue($emitter->isResponseEmpty(new Response()));
    }

    public function testCachedSizeCannotHideDataOrOverrideTheReadLimit(): void
    {
        $handle = fopen('php://memory', 'w+');
        self::assertIsResource($handle);
        $response = new Response(200, ['Content-Length' => '3'], $handle);
        // Nyholm caches the size before the producer finishes writing to the resource.
        self::assertSame(0, $response->getBody()->getSize());
        fwrite($handle, 'abcdef');

        $emitter = new Emitter();
        self::assertFalse($emitter->isResponseEmpty($response));
        self::assertSame(6, $response->getBody()->tell());
        $this->expectOutputString('abc');
        $emitter->emit($response);
    }

    public function testCheckingEmptinessDoesNotDisturbAReadFilter(): void
    {
        $handle = tmpfile();
        self::assertIsResource($handle);
        fwrite($handle, 'hello');
        rewind($handle);
        stream_filter_append($handle, 'convert.base64-encode', STREAM_FILTER_READ);
        $response = new Response(200, [], $handle);
        $emitter = new Emitter();

        self::assertFalse($emitter->isResponseEmpty($response));
        $this->expectOutputString(base64_encode('hello'));
        $emitter->emit($response);
    }

    public function testUnknownSizeProbeRestoresPositionEvenIfReadingFails(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isSeekable')->willReturn(true);
        $body->method('getSize')->willReturn(null);
        $body->method('tell')->willReturn(7);
        $body->expects(self::once())->method('rewind');
        $body->expects(self::once())->method('read')->with(1)->willThrowException(new RuntimeException('read failed'));
        $body->expects(self::once())->method('seek')->with(7);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('read failed');
        (new Emitter())->isResponseEmpty(new Response(200, [], $body));
    }

    public function testNonSeekableBodySupportsShortReadsAndStopsOnEmptyRead(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->expects(self::never())->method('rewind');
        $body->method('isSeekable')->willReturn(false);
        $body->method('eof')->willReturn(false);
        $body->expects(self::exactly(3))->method('read')->with(2)->willReturn('0', 'ab', '');
        $response = new Response(200, [], $body);
        $emitter = new Emitter(responseChunkSize: 2);

        self::assertFalse($emitter->isResponseEmpty($response));
        $this->expectOutputString('0ab');
        $emitter->emit($response);
    }

    public function testShortReadsCountActualBytesAgainstTheLimit(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('eof')->willReturn(false);
        $sizes = [];
        $body->expects(self::exactly(3))->method('read')->willReturnCallback(
            static function (int $size) use (&$sizes): string {
                $sizes[] = $size;
                return 'a';
            }
        );

        $this->expectOutputString('aaa');
        (new Emitter(responseChunkSize: 2))->emit(new Response(200, ['Content-Length' => '3'], $body));
        self::assertSame([2, 2, 1], $sizes);
    }

    public function testDisconnectStopsReadingAfterTheCurrentChunk(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('eof')->willReturn(false);
        $body->expects(self::once())->method('read')->with(4096)->willReturnCallback(static function (): string {
            Sapi::$connectionStatus = CONNECTION_ABORTED;
            return 'first';
        });

        $this->expectOutputString('first');
        (new Emitter())->emit(new Response(200, [], $body));
    }
}
