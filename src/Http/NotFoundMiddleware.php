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

namespace App\Http;

use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Gives a 404 with nothing in it a body that says so.
 *
 * The router answers a path nobody declared with a status and no body, which a browser shows as a blank page. This says
 * it in one line, or in JSON for a reader that asks for it. `config/http.php` names it; without that line the answer is
 * the empty one again (greenhouse decisions/0673).
 *
 * It writes only where nobody did. Any other status, a 404 with a body or a type of its own, and one whose length is not
 * known are handed over as they came. What was asked for is never said back.
 */
final class NotFoundMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        if ($response->getStatusCode() !== 404 || $response->hasHeader('Content-Type') || $response->getBody()->getSize() !== 0) {
            return $response;
        }

        [$type, $body] = self::asksForJson($request)
            ? ['application/json', '{"error":"not_found","status":404}']
            : ['text/plain', '404 Not Found'];

        return $response
            ->withoutHeader('Content-Length')
            ->withHeader('Content-Type', $type . '; charset=utf-8')
            // A cache may keep a 404, and this one is not the same for every reader.
            ->withAddedHeader('Vary', 'Accept')
            ->withBody(Stream::create($body));
    }

    /**
     * Whether the reader names JSON, and prefers it to a page or to plain text when it names those too.
     *
     * The highest `q` wins, and the first one named wins a tie. A wildcard names nothing.
     */
    private static function asksForJson(ServerRequestInterface $request): bool
    {
        [$best, $json] = [0.0, false];
        foreach (explode(',', strtolower($request->getHeaderLine('Accept'))) as $range) {
            $named = preg_match('~^\s*(?:(application/(?:[^\s;]+\+)?json)|text/(?:html|plain|\*))\s*(?:;|$)~', $range, $type);
            $weight = preg_match('~;\s*q\s*=\s*([\d.]+)~', $range, $q) === 1 ? (float) $q[1] : 1.0;
            if ($named === 1 && $weight > $best) {
                [$best, $json] = [$weight, isset($type[1])];
            }
        }

        return $json;
    }
}
