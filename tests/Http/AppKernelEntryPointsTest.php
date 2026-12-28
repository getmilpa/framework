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

use App\Tests\Support\OptIn;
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

    /**
     * Skeleton tests that boot this house must go through `AppKernel::boot()` — never `config/boot.php` or
     * `config/plugins.php` with bare `Kernel::boot()`. Otherwise enabling `http:openapi` (which relies on
     * `CapabilityDefaults::beforeRoutes()`) breaks the skeleton's own test suite across every house that opts in.
     */
    public function testSkeletonTestsBootTheHouseThroughAppKernel(): void
    {
        $testsRoot = \dirname(__DIR__);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($testsRoot, \FilesystemIterator::SKIP_DOTS),
        );
        $offenders = [];
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php'
                || $file->getRealPath() === realpath(__FILE__)) {
                continue;
            }
            if (self::bootsHouseWithoutAppKernel($file->getPathname())) {
                $offenders[] = substr($file->getPathname(), strlen($testsRoot) + 1);
            }
        }
        sort($offenders);

        self::assertSame([], $offenders, 'Skeleton tests must boot via AppKernel::boot() so CapabilityDefaults::beforeRoutes() runs.');
    }

    /** When `milpa/openapi` is installed, mounting `'openapi' => '/openapi.json'` boots cleanly through AppKernel and serves 200 JSON. */
    public function testEnablingOpenApiInConfigHttpStillBootsThroughAppKernelAndServesSpec(): void
    {
        if (!OptIn::available('Milpa\\OpenApi\\OpenApiSourceInterface', 'Milpa\\OpenApi\\Http\\OpenApiController')) {
            return;
        }

        $http = $this->root . '/config/http.php';
        rename($http, $http . '.original');
        file_put_contents($http, <<<'PHP'
            <?php
            $config = require __FILE__ . '.original';
            $config['openapi'] = '/openapi.json';
            return $config;
            PHP);

        $script = <<<'PHP'
            $root = $argv[1];
            require $root . '/vendor/autoload.php';
            $kernel = \Milpa\AppRuntime\Support\AppKernel::boot($root);
            $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
            $handler = \Milpa\AppRuntime\Support\AppKernel::httpHandler($kernel, $factory, $root);
            $response = $handler->handle(new \Nyholm\Psr7\ServerRequest('GET', '/openapi.json'));
            $doc = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            echo json_encode([
                $response->getStatusCode(),
                str_starts_with($response->getHeaderLine('Content-Type'), 'application/json'),
                is_array($doc) && is_string($doc['openapi'] ?? null) && str_starts_with($doc['openapi'], '3.'),
                is_array($doc) && is_array($doc['paths'] ?? null),
            ], JSON_THROW_ON_ERROR);
            PHP;

        self::assertSame([200, true, true, true], $this->settings($script));
    }

    private static function bootsHouseWithoutAppKernel(string $path): bool
    {
        $raw = token_get_all((string) file_get_contents($path));
        $tokens = array_values(array_filter(
            $raw,
            static fn (array|string $t): bool => !\is_array($t) || !\in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true),
        ));
        $aliases = self::runtimeKernelAliases($tokens);
        $count = \count($tokens);
        $readsHouseConfig = false;
        $callsHouseKernelBoot = false;

        for ($i = 0; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if (\is_array($tok) && \in_array($tok[0], [\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE], true)) {
                if (str_contains($tok[1], 'config/boot.php') || str_contains($tok[1], 'config/plugins.php')) {
                    $readsHouseConfig = true;
                }
                continue;
            }
            if (self::isBareKernelBootCall($tokens, $i, $aliases) && !self::isSyntheticZeroPluginBoot($tokens, $i + 3)) {
                $callsHouseKernelBoot = true;
            }
        }

        return $readsHouseConfig && $callsHouseKernelBoot;
    }

    /**
     * True only when `Kernel::boot([...])` passes a single inline array literal that never declares a `plugins` key.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function isSyntheticZeroPluginBoot(array $tokens, int $openParen): bool
    {
        $count = \count($tokens);
        $first = $tokens[$openParen + 1] ?? null;
        if ($first !== '[' && (!\is_array($first) || $first[0] !== \T_ARRAY)) {
            return false;
        }
        $depth = 0;
        $arrayClosed = false;
        for ($j = $openParen; $j < $count; ++$j) {
            $tok = $tokens[$j];
            if ($arrayClosed) {
                return $tok === ')';
            }
            if ($tok === '(' || $tok === '[') {
                ++$depth;
                continue;
            }
            if ($tok === ')' || $tok === ']') {
                --$depth;
                if ($depth === 1) {
                    $arrayClosed = true;
                } elseif ($depth === 0) {
                    return true;
                }
                continue;
            }
            if ($depth === 2 && \is_array($tok) && ($tok[0] === \T_ELLIPSIS
                || ($tok[0] === \T_CONSTANT_ENCAPSED_STRING && trim($tok[1], "'\"") === 'plugins'))) {
                return false;
            }
        }

        return false;
    }

    /**
     * Collect unqualified class names that refer to `Milpa\Runtime\Kernel` in this file.
     *
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return list<string>
     */
    private static function runtimeKernelAliases(array $tokens): array
    {
        $aliases = [];
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (!\is_array($tokens[$i]) || $tokens[$i][0] !== \T_USE || ($tokens[$i + 1] ?? null) === '(') {
                continue;
            }
            $prefix = '';
            $name = '';
            $inGroup = false;
            for ($j = $i + 1; $j < $count && $tokens[$j] !== ';'; ++$j) {
                $tok = $tokens[$j];
                if ($tok === '{') {
                    $prefix = ltrim($name, '\\');
                    $name = '';
                    $inGroup = true;
                    continue;
                }
                if ($tok === '}' || $tok === ',') {
                    self::recordKernelAlias($prefix . ltrim($name, '\\'), 'Kernel', $aliases);
                    $name = '';
                    if ($tok === '}') {
                        $inGroup = false;
                        $prefix = '';
                    }
                    continue;
                }
                if (\is_array($tok) && $tok[0] === \T_AS && isset($tokens[$j + 1]) && \is_array($tokens[$j + 1])) {
                    self::recordKernelAlias($prefix . ltrim($name, '\\'), $tokens[$j + 1][1], $aliases);
                    $name = '';
                    ++$j;
                    continue;
                }
                if (\is_array($tok) && \in_array($tok[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NS_SEPARATOR], true)) {
                    $name .= $tok[1];
                }
            }
            if (!$inGroup && $name !== '') {
                self::recordKernelAlias($prefix . ltrim($name, '\\'), 'Kernel', $aliases);
            }
        }

        return array_values(array_unique($aliases));
    }

    /** @param list<string> $aliases */
    private static function recordKernelAlias(string $fqn, string $alias, array &$aliases): void
    {
        if (strtolower($fqn) === 'milpa\\runtime\\kernel') {
            $aliases[] = strtolower($alias);
        }
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param list<string>                         $aliases
     */
    private static function isBareKernelBootCall(array $tokens, int $i, array $aliases): bool
    {
        if (!\is_array($tokens[$i]) || !isset($tokens[$i + 1], $tokens[$i + 2], $tokens[$i + 3])) {
            return false;
        }
        if (!\is_array($tokens[$i + 1]) || $tokens[$i + 1][0] !== \T_DOUBLE_COLON
            || !\is_array($tokens[$i + 2]) || $tokens[$i + 2][0] !== \T_STRING || strtolower($tokens[$i + 2][1]) !== 'boot'
            || $tokens[$i + 3] !== '(') {
            return false;
        }
        $target = strtolower(ltrim($tokens[$i][1], '\\'));
        if (\in_array($tokens[$i][0], [\T_NAME_FULLY_QUALIFIED, \T_NAME_QUALIFIED], true)) {
            return $target === 'milpa\\runtime\\kernel';
        }

        return $tokens[$i][0] === \T_STRING && \in_array($target, $aliases, true);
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
