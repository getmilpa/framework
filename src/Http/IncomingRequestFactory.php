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

use Milpa\Http\Server\IncomingRequestFactory as HttpIncomingRequestFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The name this app's entry points use for the factory of `milpa/http`, which owns the rule about Host.
 *
 * The server supplies Host exactly once: PSR-17 seeds one from the URI, and it is dropped before the headers
 * arrive (greenhouse decisions/0663). A new entry point can use {@see HttpIncomingRequestFactory} itself.
 */
final class IncomingRequestFactory implements ServerRequestFactoryInterface
{
    private readonly HttpIncomingRequestFactory $http;

    public function __construct(ServerRequestFactoryInterface $factory)
    {
        $this->http = new HttpIncomingRequestFactory($factory);
    }

    /** What `public/index.php` and `public/worker.php` read each request with. */
    public static function creator(Psr17Factory $psr17): ServerRequestCreator
    {
        return HttpIncomingRequestFactory::creator($psr17);
    }

    /** @param array<string, mixed> $serverParams */
    public function createServerRequest(string $method, $uri, array $serverParams = []): ServerRequestInterface
    {
        return $this->http->createServerRequest($method, $uri, $serverParams);
    }
}
