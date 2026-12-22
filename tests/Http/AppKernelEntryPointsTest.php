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
use Milpa\AppRuntime\Config\SecretOverlay;
use PHPUnit\Framework\Attributes\TestWith;

/** Exercise the shipped entry points and an external worker in an isolated house (0650). */
final class AppKernelEntryPointsTest extends IsolatedHttpTestCase
{
    #[TestWith(['index'])]
    #[TestWith(['worker'])]
    public function testEachEntryReadsOneSnapshotBeforeItBoots(string $entry): void
    {
        $file = $this->root . '/public/' . $entry . '.php';
        $source = php_strip_whitespace($file);
        foreach (['MachineOverlay', 'SecretOverlay', 'registerService', 'Milpa\Runtime\Kernel'] as $copy) {
            self::assertStringNotContainsString($copy, $source, $entry . ' must leave boot to AppKernel');
        }

        // The declarations record only their caller, never arguments or configuration values.
        $this->observe('app', 'config');
        $this->observe('boot', 'boot');
        $this->runScript(<<<'PHP'
            function frankenphp_handle_request(callable $handler): bool { return false; }
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/';
            $_SERVER['HTTP_HOST'] = 'localhost';
            ob_start();
            require $argv[1];
            ob_end_clean();
            PHP, $file);

        self::assertSame(['config', 'boot'], file($this->root . '/calls', \FILE_IGNORE_NEW_LINES));
    }

    /** A script needs only the root. Its services see machine settings, then secrets, and the same kernel. */
    public function testAnExternalWorkerGetsBothOverlaysAndItsOwnKernel(): void
    {
        $machine = $this->root . MachineOverlay::RUTA;
        $secrets = $this->root . SecretOverlay::RUTA;
        file_put_contents($machine, '{"agent":{"instructions":"local","baseUrl":"https://public.invalid"}}');
        file_put_contents($secrets, '{"agent":{"baseUrl":"https://overlay.invalid"}}');
        chmod($secrets, 0o600);

        $script = <<<'PHP'
            $root = $argv[1];
            require $root . '/vendor/autoload.php';
            $kernel = \Milpa\AppRuntime\Support\AppKernel::boot($root);
            $services = $kernel->container();
            $config = $services->get(\Milpa\Runtime\Config::class);
            echo json_encode([
                $config->get('agent.instructions'),
                $config->get('agent.baseUrl'),
                $services->get(\Milpa\Runtime\Kernel::class) === $kernel,
            ], JSON_THROW_ON_ERROR);
            PHP;
        self::assertSame(['local', 'https://overlay.invalid', true], $this->settings($script));
        unlink($secrets);
        self::assertSame(['local', 'https://public.invalid', true], $this->settings($script));
        unlink($machine);
        self::assertNotSame('local', $this->settings($script)[0]);
    }

    private function observe(string $file, string $method): void
    {
        $path = $this->root . '/config/' . $file . '.php';
        rename($path, $path . '.original');
        file_put_contents($path, str_replace('METHOD', $method, <<<'PHP'
            <?php
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? '') === \Milpa\AppRuntime\Support\AppKernel::class && $frame['function'] === 'METHOD') {
                    file_put_contents(dirname(__DIR__) . '/calls', "METHOD\n", FILE_APPEND);
                }
            }
            return require __FILE__ . '.original';
            PHP));
    }

    /** @return list<mixed> */
    private function settings(string $script): array
    {
        return json_decode($this->runScript($script, $this->root), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function runScript(string $script, string $argument): string
    {
        exec(escapeshellarg(\PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' -- ' . escapeshellarg($argument) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));

        return implode("\n", $out);
    }
}
