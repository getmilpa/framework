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

use Milpa\AppRuntime\Config\SecretOverlay;

/**
 * A CREDENTIAL HAS TO REACH THE REQUEST AND NEVER REACH GIT, and both halves are measured here.
 *
 * Before this destination existed an API key had two homes and both were wrong: `config/app.php`, the
 * file a person opens and git commits, or `.milpa/agent.json`, which is committed ON PURPOSE beside the
 * constitution because it is the acta trail. This template ships no `.env`, LOADS no `.env` and does not
 * ignore one — measured, not assumed (greenhouse decisions/0267).
 *
 * So `provider:declare` writes to `.milpa/secrets.json`, and this asserts the two properties that make
 * that safe: the front controller APPLIES it — last, over both the human's file and the machine's public
 * overlay — and this repository IGNORES it. Asked of `git check-ignore` rather than of the `.gitignore`
 * text: a rule can be present and shadowed by a later negation, and only the tool that decides knows.
 */
final class TheSecretReachesTheBrowserAndNotGitTest extends IsolatedHttpTestCase
{
    /** The overlay the HTTP entry applies last, measured by booting it with the file in place. */
    public function testWhatProviderDeclareWroteIsWhatTheHttpEntryBootsWith(): void
    {
        $secrets = $this->root . SecretOverlay::RUTA;
        $marker = 'https://only-on-this-machine.invalid/' . bin2hex(random_bytes(4));
        file_put_contents($secrets, json_encode(['agent' => ['baseUrl' => $marker]], \JSON_THROW_ON_ERROR));
        chmod($secrets, 0o600);

        self::assertSame($marker, HttpBoot::setting($this->root, 'agent.baseUrl'), 'the secret reached the browser\'s door');

        // THE CONTROL: the same entry, with the file gone, boots without it.
        unlink($secrets);
        self::assertNotSame($marker, HttpBoot::setting($this->root, 'agent.baseUrl'));
    }

    /**
     * 🚨 AND GIT REFUSES TO SEE IT — asked of `git check-ignore`, the thing that decides.
     *
     * Its sibling is the control rather than a second subject: `.milpa/agent.json` MUST stay visible to
     * git, because that overlay is what a governed change left behind and it travels with the
     * repository. A rule broad enough to hide both would erase the acta trail to protect the key.
     */
    public function testGitIgnoresTheSecretAndStillSeesTheOverlayThatTravels(): void
    {
        // create-project removes .git. Ask a disposable repository using the shipped rules, so
        // neither the checkout's index nor the developer's global ignore rules decide the result.
        $source = \dirname(__DIR__, 2);
        copy($source . '/.gitignore', $this->root . '/.gitignore');
        if (is_file($source . '/.milpa/.gitignore')) {
            copy($source . '/.milpa/.gitignore', $this->root . '/.milpa/.gitignore');
        }
        exec('git -C ' . escapeshellarg($this->root) . ' init --quiet --template= 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertTrue($this->ignored(SecretOverlay::RUTA), 'a credential in this path would be committed');
        self::assertFalse($this->ignored('/.milpa/agent.json'), 'and the acta trail is not hidden with it');
    }

    private function ignored(string $path): bool
    {
        exec(
            'git -C ' . escapeshellarg($this->root) . ' -c core.excludesFile=/dev/null check-ignore --no-index -q ' . escapeshellarg(ltrim($path, '/')) . ' 2>&1',
            $out,
            $code,
        );
        self::assertContains($code, [0, 1], 'git could not answer, and an unverifiable answer is not a yes');

        return $code === 0;
    }
}
