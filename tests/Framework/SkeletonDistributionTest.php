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
 * SKELETON RELEASE WIRING STAYS IN THE MAINTAINER TREE.
 *
 * Packagist `create-project` downloads GitHub's dist archive, which honours `export-ignore`.
 * These assertions read `.github/` and `.gitattributes`, so this file itself is export-ignored
 * and never ships into a house. House tests keep covering `.milpa/framework.json` and the stamp.
 */
final class SkeletonDistributionTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    /**
     * What a new house is born with in `config/http.php`: no route published, no document, and the one line that gives
     * a 404 its body. It is asked here and not in a test of the house, because a house may take that line out.
     */
    public function testANewHouseIsBornPublishingNothingUnderAStrictPolicyAndSayingWhatItDoesNotFind(): void
    {
        $http = require self::root() . '/config/http.php';
        self::assertIsArray($http);
        $http['middleware'] = array_map(static fn (object|string $one): string => \is_string($one) ? $one : $one::class, $http['middleware']);

        self::assertSame([
            'expose' => [],
            'openapi' => false,
            'middleware' => [\Milpa\WebSecurity\SecurityHeadersMiddleware::class, \App\Http\NotFoundMiddleware::class],
        ], $http);
    }

    /** release-please must bump the shipped stamp, or it goes stale on the next release. */
    public function testReleasePleaseBumpsTheShippedFrameworkVersion(): void
    {
        $config = json_decode((string) file_get_contents(self::root() . '/.github/release-please-config.json'), true);
        self::assertIsArray($config);
        $extra = $config['packages']['.']['extra-files'] ?? [];
        self::assertContains(
            ['type' => 'json', 'path' => '.milpa/framework.json', 'jsonpath' => '$.version'],
            $extra,
            'release-please must bump this file, or it goes stale the first release after it was written',
        );
        self::assertTrue(
            $config['skip-github-release'] ?? false,
            'release-please must not create unsigned tags or GitHub Releases',
        );
        self::assertTrue($config['bump-minor-pre-major'] ?? false);
        self::assertSame('simple', $config['packages']['.']['release-type'] ?? null);
    }

    public function testReleaseWorkflowDispatchesOnDemandAndSkipsReleasePrepCommits(): void
    {
        $yaml = (string) file_get_contents(self::root() . '/.github/workflows/release.yml');

        self::assertStringContainsString('workflow_dispatch:', $yaml);
        self::assertMatchesRegularExpression('/paths-ignore:\s*\n\s*-\s*[\'"]CHANGELOG\.md[\'"]/', $yaml);
        self::assertMatchesRegularExpression(
            '/paths-ignore:\s*\n(?:\s*-\s*[\'"][^\'"]+[\'"]\s*\n)+\s*-\s*[\'"]\.github\/\.release-please-manifest\.json[\'"]/',
            $yaml,
        );
        self::assertMatchesRegularExpression(
            '/paths-ignore:\s*\n(?:\s*-\s*[\'"][^\'"]+[\'"]\s*\n)+\s*-\s*[\'"]\.milpa\/framework\.json[\'"]/',
            $yaml,
        );
        self::assertMatchesRegularExpression(
            "/if:.*github\\.event_name == 'workflow_dispatch'/s",
            $yaml,
        );
        self::assertStringContainsString("startsWith(github.event.head_commit.message, 'chore(main): release ')", $yaml);
        self::assertStringContainsString("startsWith(github.event.head_commit.message, 'chore: release ')", $yaml);
        self::assertStringNotContainsString(
            'release-guard:',
            $yaml,
            'release-guard runs on release: published, not from release-please',
        );
    }

    public function testReleaseGuardStillListensForPublishedReleases(): void
    {
        $yaml = (string) file_get_contents(self::root() . '/.github/workflows/release-guard.yml');

        self::assertMatchesRegularExpression('/^on:\s*\n\s*release:\s*$/m', $yaml);
        self::assertMatchesRegularExpression('/types:\s*\[published\]/', $yaml);
    }

    /** The version in the shipped file is the one release-please is tracking. */
    public function testTheShippedVersionAgreesWithTheReleaseManifest(): void
    {
        $record = json_decode((string) file_get_contents(self::root() . '/.milpa/framework.json'), true);
        $manifest = json_decode((string) file_get_contents(self::root() . '/.github/.release-please-manifest.json'), true);

        self::assertIsArray($record);
        self::assertIsArray($manifest);
        self::assertSame($manifest['.'], $record['version'], 'two files naming one version is a lie waiting to happen — this is the assertion that keeps them one');
    }

    /** The release guard verifies that the shipped stamp matches the published tag. */
    public function testTheReleaseGuardChecksTheShippedStampAgainstTheTag(): void
    {
        $guardPath = self::root() . '/.github/workflows/release-guard.yml';
        self::assertFileExists($guardPath);

        $guard = (string) file_get_contents($guardPath);
        self::assertStringContainsString('contents/.milpa/framework.json?ref=$sha', $guard);
        self::assertStringContainsString('expected_version="${TAG#v}"', $guard);
        self::assertStringContainsString('"$stamped_version" = "$expected_version"', $guard);
        self::assertStringContainsString('[ "$checks_ok" = yes ] && [ "$stamp_ok" = yes ]', $guard);
    }

    /**
     * Dist archives omit maintainer-only paths and keep every file a house needs to boot and stamp.
     */
    public function testDistExportIgnoresMaintainerPathsAndKeepsTheHouse(): void
    {
        $root = self::root();
        self::assertFileExists($root . '/.gitattributes');

        $excluded = [
            '.gitattributes',
            '.githooks',
            '.github',
            'scripts',
            'CHANGELOG.md',
            'CODE_OF_CONDUCT.md',
            'CONTRIBUTING.md',
            'SECURITY.md',
            'UPGRADING.md',
            'tools/boot-proof.sh',
            'tools/coverage-floor.php',
            'tools/verify-attribution.php',
            'tests/Framework/SkeletonDistributionTest.php',
        ];
        $kept = [
            'composer.json',
            'bin/coa',
            'config/app.php',
            'public/index.php',
            'src/Plugins/HelloPlugin/HelloPlugin.php',
            'recipes/notes.json',
            'storage/.gitignore',
            'tests/Framework/TheHouseRecordsWhichFrameworkItWasBornFromTest.php',
            'tools/stamp-framework.php',
            '.milpa/framework.json',
            '.gitignore',
            'phpunit.xml',
            'phpstan.neon',
            '.php-cs-fixer.dist.php',
            'README.md',
            'GUIDE.md',
            'LICENSE',
            'NOTICE',
        ];

        foreach ($excluded as $path) {
            self::assertFileExists($root . '/' . $path, $path . ' must exist in the skeleton checkout');
            self::assertSame('set', $this->exportIgnore($path), $path . ' must be export-ignore');
        }

        foreach ($kept as $path) {
            self::assertTrue(
                file_exists($root . '/' . $path),
                $path . ' must exist in the skeleton checkout',
            );
            self::assertNotSame('set', $this->exportIgnore($path), $path . ' must ship in the dist archive');
        }
    }

    private function exportIgnore(string $path): string
    {
        $command = 'git -C ' . escapeshellarg(self::root()) . ' check-attr export-ignore -- ' . escapeshellarg($path);
        $output = [];
        exec($command, $output, $code);
        self::assertSame(0, $code, 'git check-attr must run in the skeleton checkout');
        self::assertNotEmpty($output);

        $parts = explode(': ', (string) $output[0], 3);
        self::assertCount(3, $parts);

        return $parts[2];
    }
}
