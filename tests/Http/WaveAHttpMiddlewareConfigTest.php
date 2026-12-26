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
use App\Tests\Support\TemporaryDirectory;
use Milpa\Runtime\Http\RequestHandler;
use Milpa\Runtime\Kernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Verifies the opt-in declarative HTTP middleware seam in `config/http.php` (greenhouse decisions/0650).
 */
final class WaveAHttpMiddlewareConfigTest extends TestCase
{
    /** Nothing declared is nothing in the way: the handler then runs without a pipeline. */
    public function testAHouseThatDeclaresNoneHasNone(): void
    {
        $directory = new TemporaryDirectory();
        try {
            self::assertSame([], HttpMiddlewareConfig::fromRoot($directory->path), 'no file');
            mkdir($directory->path . '/config', 0o700);
            foreach (['no key' => [], 'an empty list' => ['middleware' => []]] as $case => $config) {
                file_put_contents($directory->path . '/config/http.php', "<?php\n\nreturn " . var_export($config, true) . ";\n");
                self::assertSame([], HttpMiddlewareConfig::fromRoot($directory->path), $case);
            }
        } finally {
            $directory->remove();
        }
    }

    public function testDeclaredMiddlewareClassStringsComposeIntoRequestHandler(): void
    {
        $root = sys_get_temp_dir() . '/milpa-fw-mw-' . bin2hex(random_bytes(4));
        mkdir($root . '/config', 0o777, true);
        file_put_contents($root . '/config/http.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            return [
                'expose' => [],
                'middleware' => [
                    \App\Tests\Http\WaveAProbeMiddleware::class,
                ],
            ];
            PHP);

        try {
            $middleware = HttpMiddlewareConfig::fromRoot($root);
            self::assertSame([WaveAProbeMiddleware::class], $middleware);

            $kernel = Kernel::boot(['root' => $root]);
            $kernel->container()->registerService(WaveAProbeMiddleware::class, new WaveAProbeMiddleware());
            $response = (new RequestHandler($kernel, new Psr17Factory(), $middleware))
                ->handle(new ServerRequest('GET', '/missing'));

            self::assertSame(404, $response->getStatusCode());
            self::assertSame('1', $response->getHeaderLine('X-Framework-Wave-A'));
        } finally {
            @unlink($root . '/config/http.php');
            @rmdir($root . '/config');
            @rmdir($root);
        }
    }

    public function testInvalidMiddlewareEntryFailsClosed(): void
    {
        $root = sys_get_temp_dir() . '/milpa-fw-badmw-' . bin2hex(random_bytes(4));
        mkdir($root . '/config', 0o777, true);
        file_put_contents($root . '/config/http.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            return [
                'expose' => [],
                'middleware' => ['NotAMiddleware'],
            ];
            PHP);

        try {
            $this->expectException(\InvalidArgumentException::class);
            HttpMiddlewareConfig::fromRoot($root);
        } finally {
            @unlink($root . '/config/http.php');
            @rmdir($root . '/config');
            @rmdir($root);
        }
    }
}

/** @internal */
final class WaveAProbeMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('X-Framework-Wave-A', '1');
    }
}
