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

use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Support\KernelDefinition;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * `public/index.php` answers a boot that fails with `503` and the reason — never `200` and the fatal (greenhouse decisions/0512).
 *
 * Measured on fresh cattle (greenhouse evidence/1035 F1, evidence/1039): `php -S` and FrankenPHP classic answered
 * a house that did not boot with HTTP 200 and `Fatal error: … in /home/…` in the body. Here THIS skeleton's front
 * controller runs under a real `php -S` (the router `coa serve` uses), in a copy of the skeleton whose boot is
 * broken two ways: it throws, and it declares a class missing an interface method (a compile fatal nobody can
 * catch). The reason is shown only in `app.debug` (Rod, 2026-09-29); a configuration that does not load answers
 * generic. The positive control is the same copy with the watch's two lines taken out.
 *
 * The global middlewares of `config/http.php` are read inside the same guard. Read after it, a `middleware` this house
 * cannot use answered 200 with the message, the paths and the trace under `display_errors`, and a bare 500 without it.
 *
 * @guards a boot that throws or dies of a compile fatal answers 503 with `Milpa-House-Does-Not-Boot`; the reason
 *         only in `app.debug`, never an absolute path; the house that boots is served 200 as before
 *
 * @refuses nothing — the unwatched front controller is the control, and it answers 200 with the fatal
 */
final class ABrokenBootIsA503AndNeverA200Test extends IsolatedHttpTestCase
{
    public function testABootThatFailsIsA503AndSaysWhyOnlyInDebug(): void
    {
        $app = (string) file_get_contents($this->root . '/config/app.php');
        $boot = (string) file_get_contents($this->root . '/config/boot.php');
        $debug = static fn (bool $on): string => str_replace("'debug' => false", "'debug' => " . ($on ? 'true' : 'false'), $app);
        $generic = "This house does not boot; it answers again as soon as it does.\n";
        [$server, $port] = $this->serve();
        try {
            self::assertSame(200, $this->get($port)[0], 'the house that boots is served');

            // The boot throws AFTER the configuration was read (config/boot.php, where the plugins load).
            file_put_contents($this->root . '/config/boot.php', "<?php\nthrow new \\RuntimeException('broken on purpose');\n");
            [$status, $body, $headers] = $this->get($port);
            self::assertSame(503, $status, $body);
            self::assertSame(KernelDefinition::HIDDEN_REASON, $headers['milpa-house-does-not-boot'] ?? null, 'not in debug: no reason');
            self::assertSame($generic, $body);
            self::assertSame('no-store', $headers['cache-control'] ?? null);

            // A governed setting must reach the watch before config/boot.php can throw.
            $overlay = $this->root . MachineOverlay::RUTA;
            file_put_contents($overlay, '{"app":{"debug":true}}');
            [$status, $body, $headers] = $this->get($port);
            self::assertSame(503, $status, $body);
            self::assertSame('RuntimeException: broken on purpose', $headers['milpa-house-does-not-boot'] ?? null);
            self::assertStringContainsString('broken on purpose', $body);
            self::assertStringNotContainsString($this->root, $body);
            unlink($overlay);

            file_put_contents($this->root . '/config/app.php', $debug(true));
            [$status, $body, $headers] = $this->get($port);
            self::assertSame(503, $status, $body);
            self::assertSame('RuntimeException: broken on purpose', $headers['milpa-house-does-not-boot'] ?? null);
            self::assertStringStartsWith('This house does not boot: RuntimeException: broken on purpose', $body);
            self::assertStringNotContainsString($this->root, $body);

            // A compile fatal nobody can catch, in debug.
            file_put_contents($this->root . '/config/boot.php', "<?php\nfinal class BrokenOnPurpose implements \\Countable {}\nreturn [];\n");
            [$status, $body, $headers] = $this->get($port);
            self::assertSame(503, $status, $body);
            self::assertStringStartsWith('Fatal error: Class BrokenOnPurpose contains 1 abstract method', $headers['milpa-house-does-not-boot'] ?? '');
            self::assertStringContainsString('in config/boot.php on line 2', $body);
            self::assertStringNotContainsString($this->root, $body);

            // A configuration that itself does not load: its `debug` was never read, and is not read as «on».
            file_put_contents($this->root . '/config/app.php', "<?php\nthrow new \\RuntimeException('config broken');\n");
            [$status, $body, $headers] = $this->get($port);
            self::assertSame(503, $status, $body);
            self::assertSame($generic, $body);

            // POSITIVE CONTROL: the same front controller without the watch is the defect of 1035 F1.
            file_put_contents($this->root . '/config/app.php', $debug(false));
            $index = (string) file_get_contents($this->root . '/public/index.php');
            $bare = str_replace(['$watch?->booted();', '$watch = class_exists('], ['', '$watch = null && class_exists('], $index);
            self::assertNotSame($index, $bare);
            file_put_contents($this->root . '/public/index.php', $bare);
            [$status, $body] = $this->get($port);
            self::assertSame(200, $status, 'unwatched, a compile fatal at boot is a 200');
            self::assertStringContainsString('Fatal error', $body);
            self::assertStringContainsString($this->root, $body, 'and the page carries the house\'s path');

            file_put_contents($this->root . '/public/index.php', $index);
            file_put_contents($this->root . '/config/boot.php', $boot);
            self::assertSame(200, $this->get($port)[0], 'fixed, it serves again');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** Each way `config/http.php` can name a middleware this house cannot use, whatever PHP was told to display. */
    #[TestWith(['1', 200])]
    #[TestWith(['0', 500])]
    public function testAMiddlewareTheHouseCannotUseIsA503AndShowsNoPath(string $display, int $unguarded): void
    {
        $http = (string) file_get_contents($this->root . '/config/http.php');
        $app = (string) file_get_contents($this->root . '/config/app.php');
        $index = (string) file_get_contents($this->root . '/public/index.php');
        $generic = "This house does not boot; it answers again as soon as it does.\n";
        // It loads only when somebody asks for the class, and no `catch` stops what it ends in.
        file_put_contents($this->root . '/src/Http/DiesWhenLoaded.php', "<?php\nnamespace App\\Http;\nfinal class DiesWhenLoaded implements \\Psr\\Http\\Server\\MiddlewareInterface {}\n");
        [$server, $port] = $this->serve($display);
        try {
            self::assertSame(200, $this->get($port)[0], 'control: with the middleware it is born with, the house is served');
            [$status, $body] = $this->get($port, '/nope');
            self::assertSame([404, '404 Not Found'], [$status, trim($body)], 'control: and that middleware runs');

            $cases = [
                "'x'" => "InvalidArgumentException: config/http.php 'middleware' must be a list",
                "['App\\Http\\Nobody']" => "InvalidArgumentException: config/http.php 'middleware'[0] must be",
                '[\\stdClass::class]' => "InvalidArgumentException: config/http.php 'middleware'[0] must be",
                '[App\\Http\\DiesWhenLoaded::class]' => 'Fatal error: Class App\\Http\\DiesWhenLoaded contains 1 abstract method',
            ];
            foreach ($cases as $middleware => $why) {
                file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => [], 'middleware' => {$middleware}];\n");
                file_put_contents($this->root . '/config/app.php', $app);
                [$status, $body, $headers] = $this->get($port);
                self::assertSame([503, $generic], [$status, $body], $middleware);
                self::assertSame(KernelDefinition::HIDDEN_REASON, $headers['milpa-house-does-not-boot'] ?? null, $middleware);
                self::assertSame('no-store', $headers['cache-control'] ?? null, $middleware);
                self::assertStringNotContainsString($this->root, implode("\n", $headers), $middleware);

                file_put_contents($this->root . '/config/app.php', str_replace("'debug' => false", "'debug' => true", $app));
                [$status, $body, $headers] = $this->get($port);
                self::assertSame(503, $status, $middleware);
                self::assertStringStartsWith($why, $headers['milpa-house-does-not-boot'] ?? '', 'in debug it says why');
                self::assertStringContainsString($why, $body);
                self::assertStringNotContainsString($this->root, $body . implode("\n", $headers), $middleware);
            }

            // POSITIVE CONTROL: the same front controller that says «booted» before it reads them is the defect.
            file_put_contents($this->root . '/config/app.php', $app);
            $early = str_replace(['$watch?->booted();', '$middleware = HttpMiddlewareConfig::fromRoot($root);'], ['', "\$watch?->booted();\n\$middleware = HttpMiddlewareConfig::fromRoot(\$root);"], $index, $moved);
            self::assertSame(2, $moved);
            file_put_contents($this->root . '/public/index.php', $early);
            file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => [], 'middleware' => 'x'];\n");
            [$status, $body] = $this->get($port);
            self::assertSame($unguarded, $status);
            self::assertSame($display === '1', str_contains($body, $this->root), 'the path reaches the page exactly when PHP displays errors');

            file_put_contents($this->root . '/public/index.php', $index);
            file_put_contents($this->root . '/config/http.php', $http);
            self::assertSame(200, $this->get($port)[0], 'fixed, it serves again');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** @return array{0: resource, 1: int} */
    private function serve(string $display = '1'): array
    {
        for ($try = 0; $try < 5; ++$try) {
            // The system names a port nobody holds. A number of our own can be somebody else's server, which would answer for this one.
            $free = stream_socket_server('tcp://127.0.0.1:0');
            if ($free === false) {
                self::fail('no port is free here');
            }
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
            fclose($free);
            $server = proc_open(
                [\PHP_BINARY, '-d', 'display_errors=' . $display, '-d', 'opcache.enable_cli=0', '-S', '127.0.0.1:' . $port, '-t', $this->root . '/public', $this->root . '/public/router.php'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            // Not an assertion: a server that is slow to answer is started again, and the suite would count one more each time.
            if (!\is_resource($server)) {
                self::fail('php -S could not be started');
            }
            for ($wait = 0; $wait < 50; ++$wait) {
                usleep(40_000);
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if ($socket !== false) {
                    fclose($socket);

                    return [$server, $port];
                }
                if (!proc_get_status($server)['running']) {
                    break;
                }
            }
            proc_terminate($server);
            proc_close($server);
        }
        self::markTestSkipped('php -S could not bind a port here');
    }

    /** @return array{0: int, 1: string, 2: array<string, string>} */
    private function get(int $port, string $path = '/'): array
    {
        $body = @file_get_contents('http://127.0.0.1:' . $port . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]));
        $headers = [];
        $status = 0;
        $lines = \function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
        foreach ($lines ?? [] as $line) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', $line, $m) === 1) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        return [$status, (string) $body, $headers];
    }
}
