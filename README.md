# HTTP-Emitter

[![Latest Version on Packagist](https://img.shields.io/packagist/v/solophp/http-emitter.svg)](https://packagist.org/packages/solophp/http-emitter)
[![Tests](https://github.com/SoloPHP/HTTP-Emitter/actions/workflows/tests.yml/badge.svg)](https://github.com/SoloPHP/HTTP-Emitter/actions/workflows/tests.yml)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](https://opensource.org/licenses/MIT)

PSR-7 HTTP Response Emitter for PHP 8.1+. Implements `Solo\Contracts\Http\EmitterInterface`, so it plugs straight into [solophp/application](https://github.com/solophp/application).

## Installation

```bash
composer require solophp/http-emitter
```

## Usage

```php
use Solo\HttpEmitter\Emitter;

$emitter = new Emitter();
$emitter->emit($response);
```

The emitter reads up to 4096 bytes at a time. You can change the chunk size in the constructor.

```php
$emitter = new Emitter(responseChunkSize: 65536);
```

`$emitter->isResponseEmpty($response)` checks whether the emitter would send a body. It preserves the position of a seekable stream. For a non-seekable stream, it can only confirm emptiness from the response metadata or an end-of-stream signal.

### With solophp/application

Register the emitter in a service provider.

```php
use Solo\Contracts\Http\EmitterInterface;
use Solo\HttpEmitter\Emitter;

$container->set(EmitterInterface::class, fn() => new Emitter());
```

`Application::run()` resolves `EmitterInterface` from the container and emits the response returned by the middleware pipeline.

## Behavior

- The status line is sent last so `Location` cannot reset the status to `302`. PHP receives an HTTP/1.0 or HTTP/1.1 status line. The web server handles HTTP/2 and HTTP/3 negotiation
- Set `Content-Length` and `Transfer-Encoding` on the PSR-7 response. The emitter removes any previously queued PHP values for these two headers
- Repeated header values are sent separately. `Set-Cookie` preserves cookies already queued by PHP
- Seekable bodies are rewound before output. Non-seekable bodies are read from their current position
- A valid `Content-Length` caps the number of bytes read. Equal lengths are combined into one header. Invalid, conflicting or overflowing values are omitted and the stream is read to the end
- If a seekable body reports fewer bytes than the declared length, the emitter omits the header and keeps the read limit. Stream metadata can be stale or reflect the size before filtering
- `Transfer-Encoding` takes precedence over `Content-Length`. The emitter passes transfer-coded bytes through as supplied. For ordinary streams, leave transfer coding to the web server
- The body is skipped entirely for `HEAD`, successful `CONNECT`, `1xx`, `204`, `205`, `304` and zero-length responses. The HTTP method comes from `$_SERVER['REQUEST_METHOD']`
- `HEAD` and `304` can retain the resource length. `1xx`, `204` and successful `CONNECT` omit both framing headers. For `205`, an explicit length is sent as zero
- Output stops early if the client disconnects
- If headers were already sent, only the body is emitted

## Production notes

- Keep `display_errors` off. Any output before `emit()` (a warning, a BOM or blank line before `<?php`, a stray `echo`) makes PHP send its default headers early, and the emitter can then only send the body
- `emit()` runs after the middleware pipeline, so error-handling middleware doesn't see failures while the body is read. Use a global exception handler to log those errors
- Bodies are sent in chunks, so memory use stays flat for large responses, unless `emit()` runs inside an `ob_start()` without a chunk size

## Requirements

- PHP ^8.1
- PSR HTTP Message ^1.1 or ^2.0
- solophp/contracts ^1.1

## Testing

```bash
composer install

# Composer validation, code style, static analysis and tests
composer check

# Run tests
composer test

# Test PHP's built-in HTTP server with curl
sh tests/http.sh

# Static analysis
composer stan

# Code style check
composer cs

# Code style fix
composer cs-fix
```

## License

MIT
