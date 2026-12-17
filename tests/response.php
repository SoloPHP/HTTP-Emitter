<?php

declare(strict_types=1);

use Nyholm\Psr7\Response;
use Solo\HttpEmitter\Emitter;

require dirname(__DIR__) . '/vendor/autoload.php';

// Simulate stale headers from code that ran before the PSR-7 handler.
header('Content-Length: 2');
header('Transfer-Encoding: chunked');

(new Emitter())->emit(new Response(201, ['Location' => '/created'], 'hello', '2'));
