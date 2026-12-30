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

use App\Tests\Http\IsolatedHttpTestCase;
use Milpa\AppRuntime\Agent\TrialRunner;

/**
 * What the README and the guide tell a newcomer to type, typed: in a private copy of the house, with an empty
 * keyring. The files come from the documents themselves, so an example cannot drift from what runs.
 *
 * The documents ship into every house and their owner may rewrite them: without an example, its test skips.
 */
final class TheGuideExamplesWorkTest extends IsolatedHttpTestCase
{
    private const string SOURCE = __DIR__ . '/../..';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['bin/coa', 'composer.json'] as $file) {
            $this->write($file, (string) file_get_contents(self::SOURCE . '/' . $file));
        }
    }

    /**
     * Without a version, Composer answers a PHP that lacks sodium with an older release that does not declare it,
     * writes its files and stops: 81 of them and no `vendor/`. From 0.65.2 on the house declares it, so a floor
     * there is refused before anything is written. A caret would do too, and would keep people on an old minor.
     */
    public function testTheFirstCommandCannotFallBackToAReleaseThatBreaksHalfway(): void
    {
        $readme = (string) @file_get_contents(self::SOURCE . '/README.md');
        if (preg_match('/^composer create-project (.*) my-app$/m', $readme, $command, \PREG_OFFSET_CAPTURE) !== 1) {
            self::markTestSkipped('this README does not say how to create a house');
        }

        self::assertSame(1, preg_match('/^"milpa\/framework:>=(\d+\.\d+\.\d+)"$/', $command[1][0], $floor), 'quoted, because of the `>`: ' . $command[1][0]);
        self::assertTrue(version_compare($floor[1], '0.65.2', '>='), $floor[1]);
        $check = strpos($readme, 'extension_loaded("sodium")');
        self::assertNotFalse($check);
        self::assertLessThan($command[0][1], $check, 'the check comes first');
    }

    /** Pasted whole, the check has to stop Composer and not only say something. `-n` is how most builds lose sodium. */
    public function testTheFirstCommandReachesComposerOnlyWhenThisPhpHasSodium(): void
    {
        if (preg_match('/^```bash\n(php -r .*?^composer create-project .*? my-app)$/ms', (string) @file_get_contents(self::SOURCE . '/README.md'), $block) !== 1) {
            self::markTestSkipped('this README does not check for sodium before it creates a house');
        }
        $this->write('typed.sh', $block[1] . "\n");
        $this->write('fake/composer', "#!/bin/sh\necho composer ran\n");
        foreach (['', ' -n'] as $flags) {
            $this->write('fake/php', "#!/bin/sh\nexec '" . \PHP_BINARY . "'{$flags} \"\$@\"\n");
            foreach (['php', 'composer'] as $fake) {
                self::assertTrue(chmod($this->root . '/fake/' . $fake, 0o700));
            }
            $path = 'PATH=' . $this->root . '/fake:' . getenv('PATH');
            $loaded = $this->runs('env', $path, 'php', '-r', 'echo extension_loaded("sodium") ? "yes" : "no";')[1];

            self::assertContains($loaded, ['yes', 'no']);
            self::assertSame(
                $loaded === 'yes' ? [0, "composer ran\n"] : [1, "Install ext-sodium first\n"],
                $this->runs('env', $path, 'sh', 'typed.sh'),
            );
        }
    }

    public function testTheOperationOfTheGuideAnswersAsTheGuideSays(): void
    {
        $this->write('src/Plugins/GardenPlugin/GardenPlugin.php', $this->example('final class GardenPlugin'));
        $this->enlist('\App\Plugins\GardenPlugin\GardenPlugin::class,');

        self::assertSame([0, 'hours: 9 to 5'], $this->coa('garden:hours', '--garden=north', pick: '/^hours: .*$/m'));
        self::assertSame(1, $this->coa('garden:hours', '--garden=west')[0], 'an answer of no is a failed command');
        // The control of `effects`: the same operation without it asks for a signature to read.
        $this->write('src/Plugins/GardenPlugin/GardenPlugin.php', str_replace('effects: EffectProfile::readOnly(),', '', $this->example('final class GardenPlugin')));
        [$exit, $said] = $this->coa('garden:hours', '--garden=north');
        self::assertSame(1, $exit, $said);
        self::assertStringContainsString('--sign', $said);
    }

    public function testLiveScreensSayWhatTheyLackAndWorkOnceTheyHaveIt(): void
    {
        $this->enlist(trim($this->example('LivePlugin::class,')));

        [, $without] = $this->coa('screen:types', '--json');
        self::assertStringContainsString('"operational":false', $without);
        self::assertStringContainsString('provider:declare --key=live.secret', $without);

        $this->write('.milpa/secrets.json', (string) json_encode(['live' => ['secret' => bin2hex(random_bytes(32))]]));
        chmod($this->root . '/.milpa/secrets.json', 0o600);
        [$exit, $with] = $this->coa('screen:types', '--json');
        self::assertSame(0, $exit, $with);
        self::assertStringContainsString('"callout"', $with, 'the screen the guide declares is made of one');
    }

    /** An agent runs this suite in a trial, and what a trial is told of itself is not for the houses its tests make. */
    public function testTheCopyIsNotToldOfTheTrialThatRunsThisSuite(): void
    {
        $told = getenv(TrialRunner::INSIDE_TRIAL_ENV);
        $garden = getenv('GARDEN');
        putenv(TrialRunner::INSIDE_TRIAL_ENV . '=1');
        putenv('GARDEN=north');
        try {
            $heard = $this->php('-r', 'echo json_encode([getenv("' . TrialRunner::INSIDE_TRIAL_ENV . '"), getenv("GARDEN")]);');
        } finally {
            putenv(TrialRunner::INSIDE_TRIAL_ENV . ($told === false ? '' : '=' . $told));
            putenv('GARDEN' . ($garden === false ? '' : '=' . $garden));
        }

        self::assertSame([0, '[false,"north"]'], $heard, 'and it hears everything else');
    }

    public function testTheFirstTrialNeedsNoKeyAndTouchesNothingElse(): void
    {
        if (!str_contains((string) @file_get_contents(self::SOURCE . '/GUIDE.md'), 'recipe:try --recipe=notes')) {
            self::markTestSkipped('this guide shows no trial of a recipe');
        }
        $this->write('recipes/notes.json', (string) file_get_contents(self::SOURCE . '/recipes/notes.json'));
        $before = $this->files();

        [$exit, $said] = $this->coa('recipe:try', '--recipe=notes');

        self::assertSame(0, $exit, $said);
        self::assertMatchesRegularExpression('/^promoteCommand: .* --plan=\S+ --sign$/m', $said);
        $new = array_values(array_diff($this->files(), $before));
        self::assertCount(1, $new, implode("\n", $new));
        self::assertMatchesRegularExpression('#^var/trials/recipe-notes-\w+/preview\.json$#', $new[0]);
    }

    /** `milpa/ops` is not installed here, so its script is only read by PHP. */
    public function testTheDeployScriptOfTheGuideParses(): void
    {
        $this->write('bin/deploy.php', $this->example('new DeployBridge('));

        [$exit, $said] = $this->php('-l', 'bin/deploy.php');
        self::assertSame(0, $exit, $said);
    }

    /** The one PHP block of the guide that carries `$mark`. */
    private function example(string $mark): string
    {
        preg_match_all('/^```php\n(.*?)^```$/ms', (string) @file_get_contents(self::SOURCE . '/GUIDE.md'), $blocks);
        $found = array_values(array_filter($blocks[1], static fn (string $block): bool => str_contains($block, $mark)));
        if ($found === []) {
            self::markTestSkipped("this guide shows no «{$mark}»");
        }
        self::assertCount(1, $found, "«{$mark}» is in more than one example");

        return $found[0];
    }

    /** Add a line at the end of the house's list of plugins, unless its owner already followed the guide. */
    private function enlist(string $line): void
    {
        $file = $this->root . '/config/plugins.php';
        $list = (string) file_get_contents($file);
        if (preg_match('/^\s*[^\/*\s]*\b' . preg_quote((string) preg_replace('/^.*\\\\/', '', $line), '/') . '/m', $list) === 1) {
            return;
        }
        $end = strrpos($list, '];');
        self::assertNotFalse($end);
        self::assertNotFalse(file_put_contents($file, substr_replace($list, '    ' . $line . "\n", $end, 0)));
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o700, true);
        }
        self::assertSame(\strlen($content), file_put_contents($file, $content));
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr($file->getPathname(), \strlen($this->root) + 1);
        }

        return $files;
    }

    /** @return array{int, string} the exit code and what it said, or the part of it that `$pick` matches */
    private function coa(string $operation, string $argument, string $pick = ''): array
    {
        [$exit, $said] = $this->php('bin/coa', $operation, $argument);

        return [$exit, $pick !== '' && preg_match($pick, $said, $found) === 1 ? $found[0] : $said];
    }

    /** @return array{int, string} */
    private function php(string ...$arguments): array
    {
        return $this->runs(\PHP_BINARY, ...$arguments);
    }

    /**
     * The copy is a newcomer's house and no trial, also when a trial runs this suite: told that it is one, and in a room
     * that shows it, the house would sign with a key of its own and lack nothing.
     *
     * @return array{int, string}
     */
    private function runs(string ...$command): array
    {
        $keyring = $this->root . '/storage/keyring';
        if (!is_dir($keyring)) {
            mkdir($keyring, 0o700);
        }
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->root,
            ['GNUPGHOME' => $keyring] + array_diff_key(getenv(), [TrialRunner::INSIDE_TRIAL_ENV => true]),
        );
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $said];
    }
}
