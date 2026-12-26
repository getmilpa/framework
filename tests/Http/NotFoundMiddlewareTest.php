<?php

/**
 * This file is part of milpa/framework — the skeleton a Milpa app is created from.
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
use App\Http\NotFoundMiddleware;
use App\Tests\Support\TemporaryDirectory;
use Milpa\Runtime\Http\RequestHandler;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A 404 nobody wrote a body for says so, and whatever somebody did write is handed over as it is. */
final class NotFoundMiddlewareTest extends TestCase
{
    private const string JSON = '{"error":"not_found","status":404}';
    private const string TEXT = '404 Not Found';

    #[DataProvider('readers')]
    public function testAnEmptyNotFoundSaysSoInWhatTheReaderAskedFor(?string $accept, bool $json): void
    {
        $response = $this->answer(new Response(404), $accept === null ? [] : ['Accept' => $accept]);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame($json ? self::JSON : self::TEXT, (string) $response->getBody());
        self::assertSame([
            'Content-Type' => [($json ? 'application/json' : 'text/plain') . '; charset=utf-8'],
            'Vary' => ['Accept'],
        ], $response->getHeaders());
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function readers(): iterable
    {
        yield 'no Accept' => [null, false];
        yield 'an empty one' => ['', false];
        yield 'anything' => ['*/*', false];
        yield 'any application type' => ['application/*', false];
        yield 'a browser' => ['text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8', false];
        yield 'plain text' => ['text/plain', false];
        yield 'JSON' => ['application/json', true];
        yield 'JSON in capitals' => ['Application/JSON', true];
        yield 'JSON with a parameter' => ['application/json; charset=utf-8', true];
        yield 'JSON before anything' => ['application/json, text/plain, */*', true];
        yield 'JSON after anything' => ['*/*, application/json;q=0.1', true];
        yield 'a type written in JSON' => ['application/problem+json', true];
        yield 'JSON over a page' => ['text/html;q=0.5, application/json', true];
        yield 'JSON over a page with spaces' => ['text/html ; q = 0.5 , application/json ; q = 0.6', true];
        yield 'a page over JSON' => ['application/json;q=0.5, text/html', false];
        yield 'a page before JSON' => ['text/html, application/json', false];
        yield 'JSON refused' => ['application/json;q=0', false];
        yield 'JSON refused with decimals' => ['application/json;q=0.000, */*', false];
        yield 'JSON refused after a page of less' => ['text/html;q=0, application/json;q=0', false];
        yield 'a type that only begins like it' => ['application/jsonp', false];
        yield 'a type that only ends like it' => ['text/x-application/json', false];
        yield 'JSON in a parameter' => ['text/html;profile="application/json"', false];
    }

    /** Two headers are one list. */
    public function testTheTypesMayComeInSeveralHeaders(): void
    {
        $request = (new ServerRequest('GET', '/nope'))->withHeader('Accept', ['text/html;q=0.1', 'application/json']);

        self::assertSame(self::JSON, (string) (new NotFoundMiddleware())->process($request, self::handler(new Response(404)))->getBody());
    }

    /** The same object, so nothing in it was read, moved or added to. */
    #[DataProvider('answered')]
    public function testWhatSomebodyAnsweredIsHandedOverAsItIs(Response $response): void
    {
        foreach (['application/json', 'text/html', '*/*'] as $accept) {
            self::assertSame($response, $this->answer($response, ['Accept' => $accept]));
        }
    }

    /**
     * @return iterable<string, array{Response}>
     */
    public static function answered(): iterable
    {
        yield 'a 404 with its own page' => [new Response(404, ['Content-Type' => 'text/html'], '<h1>Gone fishing</h1>')];
        yield 'a 404 with its own JSON' => [new Response(404, ['Content-Type' => 'application/json'], '{"error":"no_such_unit"}')];
        yield 'a 404 with a body and no type' => [new Response(404, [], 'no such unit')];
        yield 'a 404 with a body of one zero' => [new Response(404, [], '0')];
        yield 'a 404 with a type and no body' => [new Response(404, ['Content-Type' => 'text/plain'])];
        yield 'a page' => [new Response(200, ['Content-Type' => 'text/html'], '<h1>Home</h1>')];
        foreach ([200, 204, 304, 400, 401, 403, 405, 410, 500, 503] as $status) {
            yield "an empty {$status}" => [new Response($status)];
        }
    }

    /** A stream that cannot say how long it is may still have something to say, and asking it would spend it. */
    public function testABodyOfUnknownLengthIsNeitherReadNorReplaced(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('getSize')->willReturn(null);
        foreach (['__toString', 'getContents', 'read', 'rewind', 'seek', 'write', 'close', 'detach'] as $touch) {
            $body->expects(self::never())->method($touch);
        }
        $response = (new Response(404))->withBody($body);

        self::assertSame($response, $this->answer($response));
        self::assertSame($body, $response->getBody());
    }

    /** What the layers inside put on the response stays, and the length of the body it did not have does not. */
    public function testTheHeadersOfTheEmptyAnswerStay(): void
    {
        $response = $this->answer(new Response(404, ['X-Request-Id' => 'r1', 'Vary' => 'Origin', 'Content-Length' => '0']));

        self::assertSame('r1', $response->getHeaderLine('X-Request-Id'));
        self::assertSame('Origin, Accept', $response->getHeaderLine('Vary'));
        self::assertFalse($response->hasHeader('Content-Length'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    /** What was asked for is never said back: no way of writing it can put anything on the page. */
    public function testWhatWasAskedForIsNeverSaidBack(): void
    {
        $script = '<script>alert(1)</script>';
        foreach (["/{$script}", '/%3Cscript%3Ealert(1)%3C/script%3E', "/nope?q={$script}"] as $target) {
            foreach (['text/html' => self::TEXT, 'application/json' => self::JSON] as $accept => $said) {
                $request = (new ServerRequest('GET', 'http://localhost' . $target))
                    ->withHeader('Accept', "{$accept};x=\"{$script}\"")->withHeader('Referer', $script);
                $response = (new NotFoundMiddleware())->process($request, self::handler(new Response(404)));

                self::assertSame($said, (string) $response->getBody());
                self::assertStringNotContainsStringIgnoringCase('script', (string) json_encode($response->getHeaders()));
            }
        }
    }

    /** The house itself: the list of `config/http.php` over the kernel, and the same house once the line is taken out. */
    public function testAHouseThatNamesItAnswersAndOneThatTakesItOutDoesNot(): void
    {
        $named = $this->house(['middleware' => [NotFoundMiddleware::class]]);

        $nope = $named->handle(new ServerRequest('GET', '/nope', ['Accept' => 'application/json']));
        self::assertSame([404, self::JSON], [$nope->getStatusCode(), (string) $nope->getBody()]);
        self::assertSame(self::TEXT, (string) $named->handle(new ServerRequest('GET', '/nope'))->getBody());

        $home = $named->handle(new ServerRequest('GET', '/', ['Accept' => 'application/json']));
        self::assertSame(200, $home->getStatusCode());
        self::assertStringContainsString('<h1>', (string) $home->getBody());
        self::assertFalse($home->hasHeader('Vary'));

        $post = $named->handle(new ServerRequest('POST', '/', ['Accept' => 'application/json']));
        self::assertSame([405, 'GET', ''], [$post->getStatusCode(), $post->getHeaderLine('Allow'), (string) $post->getBody()]);

        foreach ([['middleware' => []], []] as $config) {
            $bare = $this->house($config)->handle(new ServerRequest('GET', '/nope', ['Accept' => 'application/json']));
            self::assertSame([404, '', []], [$bare->getStatusCode(), (string) $bare->getBody(), $bare->getHeaders()]);
        }
    }

    /** @param array<string, string> $headers */
    private function answer(ResponseInterface $inside, array $headers = []): ResponseInterface
    {
        return (new NotFoundMiddleware())->process(new ServerRequest('GET', '/nope', $headers), self::handler($inside));
    }

    private static function handler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    /**
     * The plugins of this app behind the middleware a `config/http.php` declares, read the way the entry points read it.
     *
     * @param array<string, mixed> $config
     */
    private function house(array $config): RequestHandler
    {
        $directory = new TemporaryDirectory();
        try {
            mkdir($directory->path . '/config', 0o700);
            file_put_contents($directory->path . '/config/http.php', "<?php\n\nreturn " . var_export($config, true) . ";\n");
            $middleware = HttpMiddlewareConfig::fromRoot($directory->path);
        } finally {
            $directory->remove();
        }

        $root = \dirname(__DIR__, 2);
        /** @var array{container: \Milpa\Interfaces\Di\DIContainerInterface, plugins: list<class-string>} $boot */
        $boot = require $root . '/config/boot.php';
        /** @var array<string, mixed> $app */
        $app = require $root . '/config/app.php';
        $kernel = Kernel::boot(['root' => $root, 'plugins' => $boot['plugins'], 'config' => $app, 'container' => $boot['container']]);

        return new RequestHandler($kernel, new Psr17Factory(), $middleware);
    }
}
