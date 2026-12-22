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

use App\Http\IncomingRequestFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Both HTTP entry points hand the router the actual Host values, in order. */
final class IncomingRequestFactoryTest extends TestCase
{
    /** @param list<string> $hosts */
    #[TestWith([['localhost:8000']], 'one host with a port')]
    #[TestWith([['localhost', 'localhost']], 'two equal values are still two')]
    #[TestWith([['other.example']], 'the supplied host may disagree with the URI')]
    public function testOnlyTheSyntheticHostIsRemoved(array $hosts): void
    {
        $creator = IncomingRequestFactory::creator(new Psr17Factory());
        $request = $creator->fromArrays(
            ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost:8000', 'REQUEST_URI' => '/'],
            ['Host' => $hosts, 'Accept' => 'text/html'],
        );

        self::assertSame($hosts, $request->getHeader('Host'));
        self::assertSame('localhost', $request->getUri()->getHost());
        self::assertSame(8000, $request->getUri()->getPort());
        self::assertSame('text/html', $request->getHeaderLine('Accept'));
    }
}
