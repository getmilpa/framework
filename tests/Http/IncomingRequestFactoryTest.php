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
use PHPUnit\Framework\Attributes\BackupGlobals;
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

    /** There is one rule about Host, and it is the one of `milpa/http`: this name stays for the entry points of an app. */
    public function testTheRuleIsTheOneOfTheHttpPackage(): void
    {
        $psr17 = new Psr17Factory();
        $server = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost:8000', 'REQUEST_URI' => '/x?a=1'];
        foreach ([[], ['Host' => 'localhost:8000'], ['Host' => ['localhost', 'other.example']], ['Accept' => 'text/html']] as $headers) {
            $ours = IncomingRequestFactory::creator($psr17)->fromArrays($server, $headers);
            $theirs = \Milpa\Http\Server\IncomingRequestFactory::creator($psr17)->fromArrays($server, $headers);

            self::assertSame($theirs->getHeaders(), $ours->getHeaders());
            self::assertSame((string) $theirs->getUri(), (string) $ours->getUri());
            self::assertSame($theirs->getMethod(), $ours->getMethod());
        }

        $request = (new IncomingRequestFactory($psr17))->createServerRequest('GET', 'http://localhost:8000/', ['REQUEST_TIME' => 1]);
        self::assertFalse($request->hasHeader('Host'));
        self::assertSame(['REQUEST_TIME' => 1], $request->getServerParams());
        self::assertSame('http://localhost:8000/', (string) $request->getUri());
    }

    /** The way `public/index.php` reads it: the router is handed the one Host the client sent, and not a second one. */
    #[BackupGlobals(true)]
    public function testTheRequestOfTheServerCarriesItsHostOnce(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost:8000', 'REQUEST_URI' => '/hours?day=1', 'QUERY_STRING' => 'day=1', 'HTTP_ACCEPT' => 'text/html'];

        $request = IncomingRequestFactory::creator(new Psr17Factory())->fromGlobals();

        self::assertSame(['localhost:8000'], $request->getHeader('Host'));
        self::assertSame('http://localhost:8000/hours?day=1', (string) $request->getUri());
        self::assertSame('text/html', $request->getHeaderLine('Accept'));
    }
}
