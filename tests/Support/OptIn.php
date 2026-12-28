<?php

/**
 * This file is part of Milpa Framework — the composer create-project starting point for a Milpa app.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/framework
 */

declare(strict_types=1);

namespace App\Tests\Support;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use PHPUnit\Framework\Assert;

/**
 * Test each property that the installed house can exercise (decisions/0013).
 *
 * Mixed tests keep their unconditional assertions. A test specific to an optional
 * dependency has two possible contracts. With the package installed it must run
 * the exercise. Without it the missing symbol must agree with Composer. This also
 * detects a missing class in an installed package and a broken autoloader.
 *
 * The positive branch is selected by the actual symbol. In particular several
 * gateway and identity contracts are interfaces, for which class_exists alone
 * would incorrectly report absence. The package list only checks negative cases.
 * MILPA_SUITE_COMPLETE requires every positive exercise in the complete suite.
 */
final class OptIn
{
    public const REPAIR = 'Milpa\DevTools\Doctor\Repair';
    public const MODEL = 'Milpa\AiGateway\LlmService';
    public const SESSIONS = 'Milpa\Agent\SessionStore';

    /** @var array<string, string> Packages owning the optional symbols the suite requests. */
    private const PACKAGES = [
        'Milpa\\Agent\\'      => 'milpa/agent',
        'Milpa\\AiGateway\\'  => 'milpa/ai-gateway',
        'Milpa\\Auth\\'       => 'milpa/auth',
        'Milpa\\Data\\'       => 'milpa/data',
        'Milpa\\DevTools\\'   => 'milpa/devtools',
        'Milpa\\EventStore\\' => 'milpa/event-store',
        'Milpa\\McpServer\\'  => 'milpa/mcp-server',
        'Milpa\\OpenApi\\'    => 'milpa/openapi',
    ];

    /**
     * Only in an isolated child. Leave the installed files intact while denying
     * the selected names through all registered Composer loaders. The caller
     * also checks the observable fallback, which a preloaded class would break.
     */
    public static function without(string ...$prefixes): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->unregister();
            spl_autoload_register(static function (string $class) use ($prefixes, $loader): void {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($class, $prefix)) {
                        return;
                    }
                }
                $loader->loadClass($class);
            });
        }
    }

    /**
     * Is every named symbol loadable right now?
     *
     * The form for a MIXED method: wrap only the frontier assertions, leave the floor outside, and
     * the method reports green on a bare app instead of vanishing into the skip count.
     */
    public static function has(string ...$symbols): bool
    {
        foreach ($symbols as $symbol) {
            if (!class_exists($symbol) && !interface_exists($symbol) && !function_exists($symbol)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Has this house DECLARED every operation provider the package's manifest names?
     *
     * Installed is not declared. `composer require` only puts the code in vendor/; it is
     * `capabilities:enable <package>` that writes the manifest's providers into config/operations.php,
     * and only then does the app offer those operations. The suite runs in both houses — a fresh one,
     * where CI installs the opt-ins with Composer alone, and one somebody already enabled — so a test that
     * asks "does the app offer X" must read the declaration instead of assuming the fresh state. The
     * invariant is the same in both: offered exactly when declared (greenhouse decisions/0552).
     */
    public static function declaresOperationsOf(string $package, string $root): bool
    {
        $manifest = $root . '/vendor/' . $package . '/composer.json';
        if (!is_file($manifest)) {
            return false;
        }

        /** @var array{extra?: array{milpa?: array{capability?: array{operations?: list<string>}}}} $read */
        $read = json_decode((string) file_get_contents($manifest), true, 512, \JSON_THROW_ON_ERROR);
        $providers = $read['extra']['milpa']['capability']['operations'] ?? [];
        if ($providers === []) {
            return false;
        }

        /** @var list<class-string> $declared */
        $declared = require $root . '/config/operations.php';
        $declared = array_map(static fn (string $class): string => ltrim($class, '\\'), $declared);
        foreach ($providers as $provider) {
            if (!\in_array(ltrim($provider, '\\'), $declared, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only a genuinely uninstalled prerequisite may select the negative path.
     * Check all missing symbols even when they belong to different packages.
     * A positive exercise must never disappear behind a typo in this list.
     */
    public static function available(string ...$symbols): bool
    {
        $available = true;
        foreach ($symbols as $symbol) {
            if (self::has($symbol)) {
                continue;
            }
            $package = self::owner($symbol);
            Assert::assertFalse(InstalledVersions::isInstalled($package), "{$package} is installed but cannot load {$symbol}");
            Assert::assertNotSame('1', getenv('MILPA_SUITE_COMPLETE'), "Missing {$symbol}. Run composer require --dev {$package}");
            $available = false;
        }

        return $available;
    }

    /** Fail on an unknown namespace instead of guessing which package to install. */
    private static function owner(string $symbol): string
    {
        foreach (self::PACKAGES as $prefix => $package) {
            if (str_starts_with($symbol, $prefix)) {
                return $package;
            }
        }

        Assert::fail("No optional package owns {$symbol}");
    }
}
