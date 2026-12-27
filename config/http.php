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

use Milpa\WebSecurity\ContentSecurityPolicy;
use Milpa\WebSecurity\SecurityHeadersMiddleware;

/**
 * Qué operaciones de esta app se atienden por HTTP.
 *
 * ── POR QUÉ ES UNA LISTA, Y POR QUÉ ESTÁ VACÍA ──────────────────────────────────────────────────
 *
 * Porque exponer una operación por la red es una decisión, no un default. `coa` y MCP corren en la
 * máquina de quien los invoca; una ruta HTTP la puede llamar cualquiera que alcance el servidor. Que
 * cada operación nueva apareciera sola en la web convertiría instalar un plugin en publicar una API.
 *
 * Es la misma postura que `config/plugins.php`: lo que corre es una decisión versionada, que alguien
 * lee en un diff.
 *
 * ── CÓMO SE PRENDE ──────────────────────────────────────────────────────────────────────────────
 *
 * Nombra los átomos que quieras servir. El nombre es el de la operación —el mismo que `coa` traduce
 * a `:`— y la ruta sale de `$op->path` si lo declara, o se deriva del nombre:
 *
 *     return ['expose' => ['plugins.list']];   →   GET /plugins
 *
 * Un átomo que declara `scopes` o `permission` NO se sirve sin una política de identidad: el arranque
 * se detiene y dice cuál falta. Registra en el contenedor un `Milpa\Console\Http\OperationHttpPolicy`
 * —`milpa/auth` publica `Milpa\Auth\Http\AuthOperationHttpPolicy`— o expón sólo operaciones sin scopes.
 *
 * `openapi` (opt-in, `false` por defecto → cero autopublicación) monta el documento OpenAPI 3.1
 * en la ruta literal indicada (p. ej. `'/openapi.json'`) cuando `milpa/openapi` está habilitado.
 * Se gobierna por CLI/MCP mediante `http:openapi` (`php bin/coa http:openapi --sign`).
 *
 * `middleware` lists the global PSR-15 middlewares, which wrap routing and dispatch in the order they are declared:
 * the first one is the outermost (e.g. `RequestScopeMiddleware`, `TelemetryMiddleware`, `CsrfMiddleware`,
 * `SessionHardeningMiddleware`, `RateLimitMiddleware`).
 *
 * A house is born with two:
 *
 * `SecurityHeadersMiddleware` sends a strict Content-Security-Policy with every answer: the browser loads what this
 * house serves, and runs no inline script, no inline style and no `eval`. Keep your pages' code in files and it changes
 * nothing. It is first so that what the others answer carries it too. To let something in, name it:
 *
 *     ContentSecurityPolicy::strict()
 *         ->withDirective('frame-ancestors', ["'self'"])
 *         ->withAddedSources('connect-src', 'https://hub.example.com')
 *         ->withAddedSources('img-src', 'data:', 'https://images.example.com')
 *
 * Only this house may frame its pages, which is how the panel previews a screen; `'none'` and `DENY` close that too.
 * `hstsMaxAge` is off: a browser that hears it once asks for HTTPS on that host, on every port, until it runs out. Turn
 * it on where the house is served over HTTPS for good.
 *
 * `NotFoundMiddleware` gives an empty 404 a body, `404 Not Found` or JSON as the reader asked, and touches nothing else.
 * Delete its line to leave a 404 empty.
 *
 * @return array{expose: list<string>, openapi?: string|false, middleware?: list<\Psr\Http\Server\MiddlewareInterface|class-string<\Psr\Http\Server\MiddlewareInterface>>}
 */
return [
    'expose' => [],
    'openapi' => false,
    'middleware' => [
        new SecurityHeadersMiddleware(
            ContentSecurityPolicy::strict()->withDirective('frame-ancestors', ["'self'"]),
            frameOptions: 'SAMEORIGIN',
            hstsMaxAge: null,
        ),
        App\Http\NotFoundMiddleware::class,
    ],
];
