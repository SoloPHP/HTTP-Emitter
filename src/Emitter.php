<?php

declare(strict_types=1);

namespace Solo\HttpEmitter;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Solo\Contracts\Http\EmitterInterface;

class Emitter implements EmitterInterface
{
    public function __construct(
        private readonly int $responseChunkSize = 4096
    ) {
        if ($responseChunkSize < 1) {
            throw new InvalidArgumentException('Response chunk size must be greater than 0');
        }
    }

    public function emit(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        $limit = $this->getContentLength($response);
        $body = $this->shouldSkipBody($status, $limit) ? null : $response->getBody();

        if (!headers_sent()) {
            $this->emitHeaders($response, $status, $this->headerLength($body, $limit));
        }

        if ($body !== null) {
            $this->emitBody($body, $limit);
        }
    }

    /** Check for an empty response without consuming any of the body. */
    public function isResponseEmpty(ResponseInterface $response): bool
    {
        if ($this->shouldSkipBody($response->getStatusCode(), $this->getContentLength($response))) {
            return true;
        }

        $body = $response->getBody();
        if (!$body->isSeekable()) {
            return $body->eof();
        }

        // Seeking back does not reset stateful PHP filters. Avoid probing known non-empty streams.
        if (($body->getSize() ?? 0) > 0) {
            return false;
        }

        // A cached zero can be stale when the underlying resource is shared.
        $position = $body->tell();
        try {
            $body->rewind();
            return $body->read(1) === '';
        } finally {
            $body->seek($position);
        }
    }

    private function headerLength(?StreamInterface $body, ?int $limit): ?int
    {
        if ($limit === null || !$body?->isSeekable()) {
            return $limit;
        }

        // A filter can change the byte count. Omit a suspect length but keep the original read limit.
        $size = $body->getSize();
        return $size !== null && $size < $limit ? null : $limit;
    }

    private function emitHeaders(ResponseInterface $response, int $status, ?int $length): void
    {
        // PHP may already have queued framing for a different body.
        header_remove('Content-Length');
        header_remove('Transfer-Encoding');

        $omitFraming = $this->forbidsFramingHeaders($status);
        foreach ($response->getHeaders() as $name => $values) {
            // Numeric header names come back from getHeaders() as int keys
            $name = (string) $name;
            $lower = strtolower($name);

            if ($lower === 'transfer-encoding' && ($omitFraming || $status === 205)) {
                continue;
            }

            if ($lower === 'content-length') {
                if ($omitFraming || $length === null) {
                    continue;
                }
                $values = [(string) ($status === 205 ? 0 : $length)];
            }

            $replace = $lower !== 'set-cookie';
            foreach ($values as $value) {
                header($name . ': ' . $value, $replace);
                $replace = false;
            }
        }

        // PHP expects an HTTP/1.x status line. The web server negotiates HTTP/2 and HTTP/3.
        $version = $response->getProtocolVersion() === '1.0' ? '1.0' : '1.1';
        // Send the status last because PHP can change it to 302 for Location.
        header(sprintf('HTTP/%s %d %s', $version, $status, $response->getReasonPhrase()), true, $status);
    }

    private function emitBody(StreamInterface $body, ?int $remaining): void
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }

        while ($remaining !== 0 && connection_status() === CONNECTION_NORMAL && !$body->eof()) {
            $size = $remaining === null ? $this->responseChunkSize : min($this->responseChunkSize, $remaining);
            $data = $body->read($size);
            if ($data === '') {
                break;
            }

            echo $data;
            if ($remaining !== null) {
                $remaining -= strlen($data);
            }
        }
    }

    private function getContentLength(ResponseInterface $response): ?int
    {
        $line = $response->getHeaderLine('Content-Length');
        if ($line === '' || $response->hasHeader('Transfer-Encoding')) {
            return null;
        }

        $length = null;
        foreach (explode(',', $line) as $value) {
            $value = trim($value, " \t");
            if (preg_match('/^[0-9]+$/D', $value) !== 1) {
                return null;
            }

            // Comparing decimal strings rejects both conflicting lengths and integer overflow.
            $length ??= (int) $value;
            if ((ltrim($value, '0') ?: '0') !== (string) $length) {
                return null;
            }
        }

        return $length;
    }

    private function shouldSkipBody(int $status, ?int $length): bool
    {
        return $length === 0
            || $this->forbidsFramingHeaders($status)
            || $status === 205
            || $status === 304
            || ($_SERVER['REQUEST_METHOD'] ?? null) === 'HEAD';
    }

    private function forbidsFramingHeaders(int $status): bool
    {
        // RFC 9110 §8.6 and RFC 9112 §6.1 forbid both Content-Length and Transfer-Encoding.
        return $status < 200
            || $status === 204
            || ($status < 300 && ($_SERVER['REQUEST_METHOD'] ?? null) === 'CONNECT');
    }
}
