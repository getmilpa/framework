<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/framework
 */

declare(strict_types=1);

use App\Http\HttpMiddlewareConfig;
use App\Http\IdentityChain;
use App\Http\IncomingRequestFactory;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\BrokenBootAnswer;
use Milpa\Runtime\Http\ExceptionMiddleware;
use Milpa\Runtime\Http\RequestHandler;
use Milpa\Runtime\Http\ResponseEmitter;
use Milpa\Runtime\Observability\ErrorLogLogger;
use Nyholm\Psr7\Factory\Psr17Factory;

require __DIR__ . '/../vendor/autoload.php';

// The built-in server can change the working directory to public/.
$root = \dirname(__DIR__);

// Watch before reading configuration. A failure here gets the generic 503 (0512).
// AppKernel::boot loads plugin classes via config/boot.php. Even a compile fatal
// there must respect the effective debug flag, so pass that same snapshot to boot.
$watch = class_exists(BrokenBootAnswer::class) ? BrokenBootAnswer::watch($root) : null;
$config = AppKernel::config($root);
$watch?->showReasons((bool) ($config['app']['debug'] ?? false));

// THE APP'S LOG, which is what makes the 500 page below tell the truth. `ErrorLogLogger` writes
// through PHP's own `error_log()` — the destination this deployment already configured, whatever it
// is: php-fpm's error log, the web server's, the console under `php -S`, stdout in a container. It
// carries a `warning` floor, so a working app's narration does not bury the one `error` line a 500's
// reference points at; `new ErrorLogLogger(LogLevel::DEBUG)` if you want the narration.
//
// It is passed HERE, to the kernel, rather than only to the middleware, because this is the logger
// the whole app then shares — the kernel registers it under `Psr\Log\LoggerInterface` and a plugin
// asks the container for the contract. Swap this line for your own PSR-3 logger and everything that
// logs follows, including the failure path below (greenhouse decisions/0286).
$logger = new ErrorLogLogger();
$kernel = AppKernel::boot($root, $logger, $config);

// Read before `booted()`: a `middleware` this house cannot use is a boot that failed, and gets the 503 above. Read after it,
// nothing caught it: 200 with the paths and the trace under `display_errors`, a bare 500 without it.
$middleware = HttpMiddlewareConfig::fromRoot($root);

// Booted: from here a failure is a request's, and `ExceptionMiddleware` answers it with a 500.
$watch?->booted();

$psr17 = new Psr17Factory();
$request = IncomingRequestFactory::creator($psr17)->fromGlobals();

$handler = new RequestHandler($kernel, $psr17, $middleware);

// La cadena de autenticación, si esta app la cableó. `AuthenticateMiddleware` resuelve el
// `Authorization: Bearer …` a un contexto verificado y lo deja en el atributo que las compuertas
// leen. Es fail-open a propósito: autenticar no es autorizar — quien decide si la falta de actor es
// un 401 o una ruta pública es la política de cada operación, no esto.
//
// Sin verificador registrado el pipeline es el de antes, y una operación con scopes simplemente no
// se puede exponer (config/http.php lo dice al arrancar).
//
// The passkey session is the SECOND principal of this chain (greenhouse decisions/0208). When the
// passkey door is wired, `PasskeyPlugin` registers `PasskeySessionMiddleware` under its own class name
// and `IdentityChain` picks it up AFTER the Bearer: it yields to a context the Bearer already decided
// (a rejected token is never laundered by a cookie), drops a session whose enrollment was revoked, and
// trusts the cookie on a mutating request only when the body is JSON and the fetch is same-origin.
// `App\Http\IdentityChain` folds whatever principals the container holds so this file does not grow a
// nesting per identity package — and a fresh app, holding none, runs the bare handler.
// NOTHING ESCAPES AS A FATAL. Measured on a fresh app before this line existed (greenhouse
// decisions/0215, F3): a controller that threw answered 500 with a ZERO-BYTE body and `text/html`
// whatever the caller's `Accept` said — and with `display_errors` on, which this app does not
// control, the message, the file path and the whole stack trace went to the CLIENT.
//
// `ExceptionMiddleware` answers a rendered 500, JSON or HTML as the caller asked, and NEVER carries
// the exception's message: the detail goes to the log, joined to the response by a reference the
// body shows. `debug` in `config/app.php` adds the class, the file and the line — where it happened,
// never what it said. It wraps the identity chain rather than sitting inside it, so a failure while
// DECIDING who you are is rendered too.
//
// THE LOGGER IS NOT `null` HERE, AND THAT USED TO BE THE WHOLE DEFECT. Measured on a fresh app
// (greenhouse decisions/0286): the body said «the detail is in this app's log» and the reference it
// showed appeared in ZERO files, because this line passed `null`. A page that names a log there is no
// log for is worse than one that says nothing — it sends whoever reads it looking for a file.
$failures = new ExceptionMiddleware($psr17, $logger, (bool) ($config['app']['debug'] ?? false));

$response = $failures->process($request, IdentityChain::around($kernel->container(), $handler));

// La emisión vive en `ResponseEmitter`: manda status + headers y luego el cuerpo. Si el cuerpo es un
// `CallbackStream` lo STREAMEA (vence el output buffering y corre el callback), así una operación puede
// servir `text/event-stream` en vivo; cualquier respuesta normal se emite igual que antes. Una línea en
// vez de tres, y con ella la app gana SSE sin tocar este archivo.
(new ResponseEmitter())->emit($response);
