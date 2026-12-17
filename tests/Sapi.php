<?php

declare(strict_types=1);

namespace Solo\HttpEmitter\Tests;

final class Sapi
{
    /** @var list<array{string, bool, int}> */
    public static array $headers = [];
    public static bool $headersSent = false;
    public static int $connectionStatus = CONNECTION_NORMAL;
}
