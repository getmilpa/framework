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

namespace App\Tests\Framework;

use App\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

/**
 * What a person meets first: `create-project` and `bin/coa`.
 *
 * `bin/coa` is RUN, in a process of its own, as a newcomer runs it: no key, no terminal, nothing signed.
 */
final class TheFirstContactWorksTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /** @var list<TemporaryDirectory> */
    private array $trees = [];

    protected function tearDown(): void
    {
        foreach ($this->trees as $tree) {
            $tree->remove();
        }
    }

    /**
     * `milpa/command` needs sodium. Declared only there, Composer finds out after it has written the
     * house, and leaves a folder with no `vendor/`. Declared here, it refuses before writing anything.
     */
    public function testTheHouseItselfDeclaresTheExtensionItCannotBeInstalledWithout(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true);

        self::assertIsArray($composer);
        self::assertIsArray($composer['require'] ?? null);
        self::assertSame('*', $composer['require']['ext-sodium'] ?? null);
    }

    public function testCoaWithoutVendorSaysWhatIsMissingInsteadOfAFatalError(): void
    {
        $house = $this->houseWithoutVendor();

        [$exit, $said] = $this->runs($house, ['bin/coa']);

        self::assertSame(1, $exit, $said);
        self::assertStringNotContainsString('Fatal error', $said);
        self::assertStringContainsString('composer install', $said);
        self::assertStringContainsString('create-project', $said);
    }

    /** `-n` loads no php.ini, which is where most builds enable sodium; the child is asked, not assumed. */
    public function testCoaWithoutVendorNamesSodiumExactlyWhenThisPhpLacksIt(): void
    {
        $house = $this->houseWithoutVendor();

        foreach ([[], ['-n']] as $flags) {
            [, $loaded] = $this->runs($house, [...$flags, '-r', 'echo extension_loaded("sodium") ? "yes" : "no";']);
            [, $said] = $this->runs($house, [...$flags, 'bin/coa']);

            self::assertContains($loaded, ['yes', 'no']);
            self::assertSame($loaded === 'no', str_contains($said, 'sodium'), $said);
        }
    }

    private function houseWithoutVendor(): string
    {
        $tree = new TemporaryDirectory();
        $this->trees[] = $tree;
        mkdir($tree->path . '/bin');
        self::assertTrue(copy(self::ROOT . '/bin/coa', $tree->path . '/bin/coa'));

        return $tree->path;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string} the exit code and everything it said
     */
    private function runs(string $directory, array $arguments): array
    {
        $keyring = new TemporaryDirectory();
        $this->trees[] = $keyring;
        $process = proc_open(
            [\PHP_BINARY, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $directory,
            ['GNUPGHOME' => $keyring->path] + getenv(),
        );
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $said];
    }
}
