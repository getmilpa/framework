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

use App\Tests\Support\TemporaryDirectory;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Operation;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Container\DIContainer;
use Milpa\Http\Routing\Route;
use App\Plugins\OperationsHttpPlugin\OperationsHttpPlugin;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 🚨 AN OPERATION THAT DEMANDS CONSENT MUST NOT BE PUBLISHED WITHOUT SOMEBODY TO JUDGE WHO IS CALLING.
 *
 * This check read exactly two things — `scopes` and `permission` — and `provider:declare` declared
 * neither. It demanded a SIGNATURE, which is what the CLI reads. So the boot guard walked past it and
 * the HTTP projector turned «needs your signature» into «needs a token I will hand you». Measured on
 * cattle: TWO SAME-ORIGIN POSTS with no session, no principal and no signature wrote a provider
 * credential (greenhouse decisions/0274).
 *
 * A gate that is right on one surface and absent on the other is a gate at the height of the lower one.
 * If the CLI demands a signature, an HTTP host must have somebody who can say who is calling.
 *
 * AND THIS GUARD CANNOT SEE A HANDLER THAT REFUSES ON ITS OWN. `session:own` needs no policy — its
 * handler reads the granted authorization and refuses without it, because there the signature is the
 * payload rather than a gate — but that lives in the BODY, not in the declaration. So it refuses on
 * what is declared, and the cost to a host that wants to expose such an operation is one line of
 * config instead of a surprise in production (greenhouse decisions/0275).
 */
final class ConsentDemandsIdentityAtBootTest extends TestCase
{
    /** Consent alone, nothing else: the guard must still refuse. */
    public function testAnOperationThatOnlyDemandsConsentIsRefusedWithoutAPolicy(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('exigen consentimiento y no declaran scope ni permiso (secret:write)');

        $this->publish([$this->consenting('secret:write')], hayPolitica: false);
    }

    /**
     * 🚨 A POLICY DOES NOT MAKE IT PUBLISHABLE, and this assertion said the opposite two hours ago.
     *
     * I wrote it on incomplete measurement: «with a policy to judge it, the same operation is
     * publishable — that is what a policy is for». Then I measured the attack on cattle WITH a policy
     * registered, and it went through — two same-origin POSTs, no session, and `agent.baseUrl` pointed
     * at the caller's server (greenhouse decisions/0278).
     *
     * A POLICY CAN ONLY EXACT WHAT THE OPERATION DECLARES. One that demands consent and declares no
     * scope and no permission hands it nothing to match, so the policy's presence is irrelevant: there
     * is no rule for it to apply. The refusal has to come first.
     */
    public function testAPolicyDoesNotMakeAnUnjudgeableOperationPublishable(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ninguna Milpa\Command\OperationHttpPolicy puede juzgarlas');

        $this->publish([$this->consenting('secret:write')], hayPolitica: true);
    }

    /** And one that DECLARES a scope is publishable with a policy — that is what a policy is for. */
    public function testAScopedOperationIsPublishableWithAPolicy(): void
    {
        $this->publish([
            new Operation(
                name: 'scoped:op',
                description: 'declares what a policy can exact',
                handler: static fn (): array => ['ok' => true],
                scopes: ['some:scope'],
            ),
        ], hayPolitica: true);
    }

    /** A scope alone still counts, as it always did — this widened the rule, it did not replace it. */
    public function testAScopeAloneStillCounts(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('scoped:op');

        $this->publish([
            new Operation(
                name: 'scoped:op',
                description: 'demands a scope and no consent',
                handler: static fn (): array => ['ok' => true],
                effects: EffectProfile::readOnly(), // unclassified, it would be refused for its consent and not for its scope
                scopes: ['some:scope'],
            ),
        ], hayPolitica: false);
    }

    /**
     * AND A READ THAT CLASSIFIED ITSELF AS HARMLESS IS STILL FREE TO PUBLISH.
     *
     * The control for the widening: a read that asks nothing of the caller must not start needing a
     * policy, or every app exposing one breaks on upgrade for no gain.
     *
     * 🚨 IT DECLARES ITS CEILING, AND THE FIRST VERSION OF THIS TEST DID NOT — which made it fail and
     * taught the distinction. An operation with NO `EffectProfile` does not «demand nothing»: GOV-05
     * makes an unclassified ceiling count as the MAXIMUM, so `Consent` demands consent for it, and the
     * guard refuses it. That is the doctrine working, not the guard over-reaching — measured on a real
     * app with milpa/admin and milpa/agent-workspace, where ZERO operations are unclassified, because
     * this family classifies. «Declares nothing» and «demands nothing» are different facts, and this
     * test conflated them (greenhouse decisions/0279).
     */
    public function testAReadThatClassifiedItselfAsHarmlessNeedsNoPolicy(): void
    {
        $this->publish([
            new Operation(
                name: 'plain:read',
                description: 'asks nothing of the caller, and says so on every axis',
                handler: static fn (): array => ['ok' => true],
                effects: new EffectProfile(
                    mutation: Mutation::None,
                    externality: Externality::None,
                    reversibility: Reversibility::NotApplicable,
                    authority: Authority::Read,
                    subject: Subject::None,
                ),
            ),
        ], hayPolitica: false);
    }

    private function consenting(string $name): Operation
    {
        return new Operation(
            name: $name,
            description: 'demands a signature and declares no scope — the shape that shipped as a hole',
            handler: static fn (): array => ['ok' => true],
            effects: new EffectProfile(mutation: Mutation::Persistent, authority: Authority::Privileged),
            mutating: true,
            requiresConfirmation: true,
        );
    }

    /**
     * Name them in `config/http.php` of a house that declares them, and ask its plugin for the routes.
     *
     * @param list<Operation> $exposed
     */
    private function publish(array $exposed, bool $hayPolitica): void
    {
        $names = array_map(static fn (Operation $operation): string => $operation->name, $exposed);
        $directory = new TemporaryDirectory();
        mkdir($directory->path . '/config', 0o700);
        file_put_contents($directory->path . '/config/plugins.php', "<?php\n\nreturn [];\n");
        file_put_contents($directory->path . '/config/operations.php', "<?php\n\nreturn [\\" . DeclaredProvider::class . "::class];\n");
        file_put_contents($directory->path . '/config/http.php', "<?php\n\nreturn " . var_export(['expose' => $names], true) . ";\n");
        DeclaredProvider::$declared = $exposed;

        $container = new DIContainer();
        if ($hayPolitica) {
            $container->registerService(OperationHttpPolicy::class, new class () implements OperationHttpPolicy {
                public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
                {
                    return null;
                }
            });
        }
        $plugin = new #[PluginMetadata(version: '0.1.0', author: 'milpa/framework', site: 'https://github.com/getmilpa/framework', name: 'GuardedOperationsHttp', type: 'Web')] class ($container) extends OperationsHttpPlugin {
            public static string $root = '';

            protected function appRoot(): string
            {
                return static::$root;
            }
        };
        $plugin::$root = $directory->path;

        try {
            self::assertSame($names, array_map(static fn (Route $route): ?string => $route->name, $plugin->routes()));
        } finally {
            DeclaredProvider::$declared = [];
            $directory->remove();
        }
    }
}

/** @internal the operations a test puts in `config/operations.php` */
final class DeclaredProvider implements CommandProvider
{
    /** @var list<Operation> */
    public static array $declared = [];

    /** @return list<Operation> */
    public function operations(): array
    {
        return self::$declared;
    }
}
