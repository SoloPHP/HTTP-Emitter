<?php

declare(strict_types=1);

namespace Solo\HttpEmitter;

use Solo\HttpEmitter\Tests\Sapi;

// CLI does not retain headers. Capture only the emitter's calls to PHP.
function headers_sent(): bool
{
    return Sapi::$headersSent;
}

function header(string $line, bool $replace = true, int $code = 0): void
{
    Sapi::$headers[] = [$line, $replace, $code];
}

function header_remove(string $name): void
{
    Sapi::$headers = array_values(array_filter(
        Sapi::$headers,
        static fn(array $header): bool => stripos($header[0], $name . ':') !== 0
    ));
}

function connection_status(): int
{
    return Sapi::$connectionStatus;
}
