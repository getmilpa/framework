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

namespace App\Tests\Http;

use App\Http\HttpMiddlewareConfig;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\Runtime\Http\RequestHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;

/** A new house sends the strict policy with everything it answers, and nobody has to turn it on (greenhouse decisions/0675). */
final class TheHouseSendsAStrictPolicyTest extends IsolatedHttpTestCase
{
    private const string POLICY = "base-uri 'self'; connect-src 'self'; default-src 'self'; font-src 'self'; form-action 'self'; "
        . "frame-ancestors 'self'; img-src 'self'; object-src 'none'; script-src 'self'; style-src 'self'";

    public function testEveryAnswerCarriesTheSamePolicy(): void
    {
        foreach (['/' => 200, '/welcome/home.css' => 200, '/design/milpa-tokens.css' => 200, '/design/none.css' => 404, '/nobody/declared/it' => 404] as $path => $status) {
            $response = $this->get('http://localhost' . $path);
            self::assertSame($status, $response->getStatusCode(), $path);
            // The whole value: a nonce, an `unsafe-*` or a source nobody decided on would show here.
            self::assertSame([self::POLICY], $response->getHeader('Content-Security-Policy'), $path);
            self::assertSame(['nosniff'], $response->getHeader('X-Content-Type-Options'), $path);
            self::assertSame(['SAMEORIGIN'], $response->getHeader('X-Frame-Options'), $path . ': the panel frames the screen it previews');
        }
        self::assertSame('404 Not Found', (string) $this->get('http://localhost/nobody/declared/it')->getBody(), 'the empty 404 still says so');
    }

    /** A page the browser and a proxy may keep: the headers add no cookie and say nothing about its cache. */
    public function testItLeavesTheCacheAlone(): void
    {
        $response = $this->get('http://localhost/');

        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertFalse($response->hasHeader('Cache-Control'));
        self::assertSame($response->getHeaders(), $this->get('http://localhost/')->getHeaders(), 'nothing in them is made for one request');
    }

    /** One visit over HTTPS would keep `localhost`, on every port, away from the browser for a year. */
    public function testItDoesNotPinTheHostToHttps(): void
    {
        self::assertFalse($this->get('https://localhost/')->hasHeader('Strict-Transport-Security'));
    }

    private function get(string $url): ResponseInterface
    {
        $factory = new Psr17Factory();

        return (new RequestHandler(AppKernel::boot($this->root), $factory, HttpMiddlewareConfig::fromRoot($this->root)))
            ->handle($factory->createServerRequest('GET', $url));
    }
}
