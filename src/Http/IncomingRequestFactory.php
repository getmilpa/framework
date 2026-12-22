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

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Let the server supply Host exactly once (greenhouse decisions/0663).
 *
 * PSR-17 seeds Host from the URI. Nyholm then appends every incoming header, so one
 * real Host looked like two and the router refused even GET /. Remove only the seed,
 * before the headers arrive. The router still sees every value the server provided.
 */
final class IncomingRequestFactory implements ServerRequestFactoryInterface
{
    private function __construct(private readonly ServerRequestFactoryInterface $factory)
    {
    }

    public static function creator(Psr17Factory $psr17): ServerRequestCreator
    {
        return new ServerRequestCreator(new self($psr17), $psr17, $psr17, $psr17);
    }

    /** @param array<string, mixed> $serverParams */
    public function createServerRequest(string $method, $uri, array $serverParams = []): ServerRequestInterface
    {
        return $this->factory->createServerRequest($method, $uri, $serverParams)->withoutHeader('Host');
    }
}
