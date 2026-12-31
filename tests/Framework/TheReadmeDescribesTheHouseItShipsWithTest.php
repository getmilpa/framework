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

use PHPUnit\Framework\TestCase;

/**
 * THE README IS THE FIRST THING A NEW HOUSE IS READ BY, and it described a house that no longer exists.
 *
 * Measured on a clone and on a `create-project` (greenhouse evidence/1085): its Layout listed
 * `src/Operations`, `src/Auth` and `src/Tui` — moved to milpa/app-runtime at 0.21 — and it showed
 * `coa agent "…"` on a house where that answers «no such command», and, once enabled, refuses unless
 * signed. Both are facts a test can read, so they stop being a matter of somebody noticing.
 *
 * The README ships into every house and its owner may rewrite it: without the sections this reads,
 * there is nothing to hold it to, and it skips instead of failing.
 */
final class TheReadmeDescribesTheHouseItShipsWithTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    public function testEveryPathTheLayoutNamesExists(): void
    {
        $layout = $this->layoutBlock();

        preg_match_all('#^(\S+)\s#m', $layout, $m);
        self::assertNotEmpty($m[1], 'the Layout block names no path');
        foreach ($m[1] as $path) {
            self::assertFileExists(self::ROOT . '/' . rtrim($path, '/'), "README Layout names «{$path}», which this house does not have");
        }
    }

    public function testEveryAgentAndTokenExampleIsSigned(): void
    {
        $readme = $this->readme();
        // Both declare a lasting change, and the terminal refuses one unsigned (greenhouse decisions/0522).
        preg_match_all('#^\$? ?php bin/coa (agent|token:new) .*$#m', $readme, $m);
        if ($m[0] === []) {
            self::markTestSkipped('this README shows no `coa agent` or `coa token:new` example');
        }

        foreach ($m[0] as $line) {
            self::assertStringContainsString('--sign', $line, "an unsigned lasting change is refused, yet the README shows: {$line}");
        }
        if (!str_contains($readme, 'php bin/coa agent ')) {
            return;
        }
        // And the agent is shown only after the capabilities that bring it.
        $agent = strpos($readme, 'php bin/coa agent ');
        foreach (['capabilities:enable milpa/ai-gateway', 'capabilities:enable milpa/agent '] as $enable) {
            $at = strpos($readme, $enable);
            self::assertNotFalse($at, "the README runs `coa agent` without ever showing `{$enable}`");
            self::assertLessThan($agent, $at, "`{$enable}` must come before the first `coa agent`");
        }
    }

    /** `coa rosetta` lives in opt-in `milpa/devtools`: any document that shows it must show enabling devtools first. */
    public function testRosettaExampleEnablesDevtoolsFirst(): void
    {
        $checked = 0;
        foreach (['README.md', 'GUIDE.md'] as $document) {
            $text = (string) @file_get_contents(self::ROOT . '/' . $document);
            $rosetta = strpos($text, 'php bin/coa rosetta');
            if ($rosetta === false) {
                continue;
            }
            ++$checked;
            $enable = strpos($text, 'capabilities:enable milpa/devtools --sign');
            self::assertNotFalse($enable, "{$document} shows `coa rosetta` without enabling `milpa/devtools` first");
            self::assertLessThan($rosetta, $enable, "{$document} must enable `milpa/devtools` before the first `coa rosetta`");
        }
        if ($checked === 0) {
            self::markTestSkipped('no document of this house shows `coa rosetta`');
        }
    }

    /**
     * Applied without its plan, a recipe needs the session store of `milpa/agent`, and unsigned it is refused: in
     * a new house, only `--plan=<digest> --sign` runs.
     */
    public function testEveryRecipeIsShownTheWayANewHouseCanApplyIt(): void
    {
        $shown = [];
        foreach (['README.md', 'GUIDE.md', ...array_map(static fn (string $path): string => 'recipes/' . basename($path), glob(self::ROOT . '/recipes/*.json') ?: [])] as $document) {
            preg_match_all('/php bin\/coa recipe:apply[^`\n]*/', (string) @file_get_contents(self::ROOT . '/' . $document), $found);
            foreach ($found[0] as $command) {
                $shown[] = [$document, $command];
            }
        }
        if ($shown === []) {
            self::markTestSkipped('no document of this house shows how to apply a recipe');
        }

        foreach ($shown as [$document, $command]) {
            self::assertMatchesRegularExpression('/ --plan=\S+ --sign\b/', $command, "{$document} shows «{$command}», which a new house refuses");
        }
    }

    /** Enabling a capability boots it confined first: a reader who has no `bwrap` learns it here and not from the refusal. */
    public function testWhoeverIsToldToEnableACapabilityIsToldAboutBwrap(): void
    {
        $told = 0;
        foreach (['README.md', 'GUIDE.md'] as $document) {
            $text = (string) @file_get_contents(self::ROOT . '/' . $document);
            if (!str_contains($text, 'capabilities:enable')) {
                continue;
            }
            ++$told;
            foreach (['bwrap', 'install bubblewrap', 'macOS'] as $word) {
                self::assertStringContainsString($word, $text, "{$document} says `capabilities:enable` and never «{$word}»");
            }
        }
        if ($told === 0) {
            self::markTestSkipped('no document of this house enables a capability');
        }
    }

    /** Without a router, the built-in server of PHP 8.3 answers 404 for `/design/milpa-tokens.css`, which is a route and not a file. */
    public function testEveryServerExampleHandsItsRequestsToAScript(): void
    {
        $examples = [];
        foreach (['README.md', 'GUIDE.md', 'CONTRIBUTING.md'] as $document) {
            preg_match_all('/php -S \S+.*?(?=[`)#]|$)/m', (string) @file_get_contents(self::ROOT . '/' . $document), $found);
            foreach ($found[0] as $example) {
                $examples[] = "{$document}: " . trim($example);
            }
        }
        if ($examples === []) {
            self::markTestSkipped('no document of this house starts the built-in server by hand');
        }

        foreach ($examples as $example) {
            self::assertMatchesRegularExpression('# -t public public/\w+\.php$#', $example);
        }
    }

    public function testTheTwoFilesOfTheSmallestAppAnswerARequest(): void
    {
        if (preg_match('/^## Smaller than this: HTTP alone$(.*?)^## /ms', $this->readme(), $section) !== 1) {
            self::markTestSkipped('this README does not show the smallest app');
        }
        preg_match_all('/^```php\n(<\?php.*?)^```/ms', $section[1], $files);
        self::assertCount(2, $files[1], 'app.php and public/index.php');
        $dir = sys_get_temp_dir() . '/milpa-smallest-' . bin2hex(random_bytes(6));
        mkdir($dir . '/public', 0o755, true);
        mkdir($dir . '/vendor');
        $autoload = var_export((string) realpath(self::ROOT . '/vendor/autoload.php'), true);
        file_put_contents($dir . '/vendor/autoload.php', "<?php return require {$autoload};");
        file_put_contents($dir . '/app.php', $files[1][0]);
        file_put_contents($dir . '/public/index.php', $files[1][1]);

        try {
            self::assertSame('200 {"sku":"A"}', $this->answers($dir, '/stock/A'));
            self::assertSame('404', trim($this->answers($dir, '/nowhere')));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    private function answers(string $dir, string $path): string
    {
        $request = var_export(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'HTTP_HOST' => 'shop.example'], true);
        $ask = "\$_SERVER = {$request} + \$_SERVER; ob_start(); require 'public/index.php'; \$body = ob_get_clean(); echo http_response_code(), ' ', \$body;";
        exec('cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg(\PHP_BINARY) . ' -r ' . escapeshellarg($ask) . ' 2>&1', $lines);

        return implode("\n", $lines);
    }

    private function readme(): string
    {
        $readme = @file_get_contents(self::ROOT . '/README.md');
        if (!\is_string($readme)) {
            self::markTestSkipped('this house has no README.md');
        }

        return $readme;
    }

    private function layoutBlock(): string
    {
        if (preg_match('/^## Layout\s*\n+```\n(.*?)\n```/ms', $this->readme(), $m) !== 1) {
            self::markTestSkipped('this README has no Layout block');
        }

        return $m[1];
    }
}
