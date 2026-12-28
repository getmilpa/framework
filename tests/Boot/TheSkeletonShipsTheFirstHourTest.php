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

namespace App\Tests\Boot;

use Milpa\AppRuntime\Recipe\Recipe;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Operation;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The first hour (greenhouse decisions/0216): what the skeleton ships so a newborn app can be
 * founded, grown and seen without hand edits.
 *
 * A recipe the app can actually apply, a router so `coa serve` reaches the kernel, and the boot-proof
 * control that none of it leaks an operation the app has not opted into.
 */
final class TheSkeletonShipsTheFirstHourTest extends TestCase
{
    /** The ones the skeleton ships: whoever owns the house may add others, and those are not judged here. */
    private const array SHIPPED = ['notes', 'api-sql-auth', 'web-forms-live', 'saas-multitenant', 'worker-jobs'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = \dirname(__DIR__, 2);
    }

    public function testTheShippedRecipeIsOneTheAppCanApply(): void
    {
        $known = array_keys(Capabilities::knownOptIns());
        $operations = $this->operations();

        foreach (self::SHIPPED as $name) {
            $file = $this->root . '/recipes/' . $name . '.json';
            $this->assertFileExists($file);
            $decl = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertIsArray($decl);

            $recipe = Recipe::fromArray($name, $decl);
            $this->assertNotNull($recipe->foundation, "recipe «{$name}» founds the house: without a foundation the agent can only read");
            $this->assertNotSame('', $recipe->foundation['domain']);
            $this->assertNotSame('', $recipe->foundation['objective']);

            // Every capability it requires is one the registry knows how to switch on — the recipe
            // never names a package `capabilities:enable` would refuse.
            foreach ($recipe->capabilities as $package) {
                $this->assertContains($package, $known, "recipe «{$name}» requires «{$package}», which no capability offers");
            }
            $this->assertContains('milpa/devtools', $recipe->capabilities, "recipe «{$name}» scaffolds, so it must switch the generators on first");

            $this->assertNotSame([], $recipe->work, "recipe «{$name}» with no work is a foundation, not a recipe");
            $made = [];
            foreach ($recipe->work as $step) {
                $this->assertArrayHasKey('op', $step);
                $this->assertContains($step['op'], ['make', 'plugins.register'], "shipped recipe «{$name}» scaffolds and registers what it scaffolded; every other origin of work is a capability");
                $args = $step['args'] ?? null;
                self::assertIsArray($args);
                if ($step['op'] === 'plugins.register') {
                    // A recipe runs an operation under its own name: `plugins:register`, as the terminal takes it, is none.
                    self::assertArrayHasKey($step['op'], $operations);
                    self::assertSame($operations[$step['op']]->inputSchema['required'] ?? null, array_keys($args));
                    self::assertContains($args['name'], $made, "recipe «{$name}» registers a plugin that no earlier step makes");
                    continue;
                }
                foreach (['what', 'plugin', 'name'] as $required) {
                    $this->assertArrayHasKey($required, $args, "`make` requires `{$required}` in recipe «{$name}»");
                }
                $made[] = $args['plugin'];
            }
        }
    }

    /**
     * A plugin that is made and not registered does not boot: its routes are a 404 and its operations are not offered.
     * It goes last, because a later step can be the one that makes the plugin or gives it something to offer.
     */
    #[DataProvider('shippedRecipes')]
    public function testAShippedRecipeEndsByRegisteringThePluginItMakes(string $name): void
    {
        $work = $this->recipe($name)['work'];
        self::assertIsArray($work);
        $made = array_values(array_unique(array_column(array_column($work, 'args'), 'plugin')));

        self::assertCount(1, $made, "recipe «{$name}» makes more than one plugin, and this test looks at one");
        self::assertSame(['op' => 'plugins.register', 'args' => ['name' => $made[0]]], end($work));
    }

    /**
     * What a recipe promises is what it leaves: a starter works when it ends, and a scaffold says that it is one before
     * anybody signs it. An operation that nobody wrote makes it a scaffold whatever its file says.
     */
    public function testAShippedRecipeSaysWhetherItWorksOrIsLeftToWrite(): void
    {
        $kinds = ['notes' => 'starter', 'api-sql-auth' => 'scaffold', 'web-forms-live' => 'starter', 'saas-multitenant' => 'scaffold', 'worker-jobs' => 'scaffold'];
        self::assertSame(self::SHIPPED, array_keys($kinds));

        foreach ($kinds as $name => $kind) {
            $declared = $this->recipe($name);
            self::assertSame($kind, $declared['kind'] ?? null, $name);
            self::assertSame($kind, Recipe::fromArray($name, $declared)->kind, "what «{$name}» declares is what the runtime reads");
            self::assertIsArray($declared['foundation']);
            self::assertIsString($declared['foundation']['domain']);
            self::assertSame($kind === 'scaffold', str_ends_with($declared['foundation']['domain'], ' (scaffold)'), $name);
        }
    }

    public function testTheWebFormIsAFormSomebodyCanSend(): void
    {
        self::assertSame([
            ['op' => 'make', 'args' => ['what' => 'form', 'plugin' => 'Contacts', 'name' => 'Inquiry', 'table' => 'inquiries', 'route' => '/contacts', 'fields' => 'name:string:80, email:string:160, message:text']],
            ['op' => 'plugins.register', 'args' => ['name' => 'Contacts']],
        ], $this->recipe('web-forms-live')['work']);
    }

    /** `make what=migration` writes the plugin that lists it when there is none, and `make what=plugin` refuses one that is there. */
    public function testTheApiMakesItsPluginBeforeTheMigrationThatGoesInIt(): void
    {
        $work = $this->recipe('api-sql-auth')['work'];
        self::assertIsArray($work);

        self::assertSame(['plugin', 'migration', 'operation'], array_column(array_column($work, 'args'), 'what'));
    }

    /** @return array<array-key, mixed> */
    private function recipe(string $name): array
    {
        $recipe = json_decode((string) file_get_contents($this->root . '/recipes/' . $name . '.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($recipe);

        return $recipe;
    }

    /** @return iterable<string, array{string}> */
    public static function shippedRecipes(): iterable
    {
        foreach (self::SHIPPED as $name) {
            yield $name => [$name];
        }
    }

    public function testTheSkeletonOffersRecipeApplyAndNothingItDidNotOptInto(): void
    {
        $offered = array_keys($this->operations());

        $this->assertContains('recipe:apply', $offered, 'the recipe capability is wired in config/operations.php');
        $this->assertContains('recipe:plan', $offered);
        $this->assertContains('recipe:list', $offered);
        $this->assertContains('capabilities:enable', $offered);
        // THE BOOT-PROOF CONTROL: opting a provider in must not leak the operations of packages the app
        // never installed — those arrive by `composer require`, not by a config line. CI installs every
        // opt-in as a dev dependency, so the assertion follows what THIS vendor holds, both ways.
        $this->assertSame(Capabilities::installed('agent'), \in_array('agent:sessions', $offered, true), 'agent:sessions is offered exactly when milpa/agent is installed');
    }

    public function testTheRouterServesARealFileItselfAndHandsTheRestToTheKernel(): void
    {
        $router = $this->root . '/public/router.php';
        $this->assertFileExists($router);

        $previous = $_SERVER['REQUEST_URI'] ?? null;
        try {
            // A real file under public/: the built-in server serves it (the router returns false).
            $_SERVER['REQUEST_URI'] = '/index.php?x=1';
            $this->assertFalse(require $router);
        } finally {
            $_SERVER['REQUEST_URI'] = $previous;
        }

        // Anything else reaches index.php — read, not executed: booting the kernel and emitting a
        // response inside a unit test is what the built-in server measurement on fresh cattle is for.
        $source = (string) file_get_contents($router);
        $this->assertStringContainsString("require __DIR__ . '/index.php';", $source);
        $this->assertStringContainsString('is_file(__DIR__ . $path)', $source);
    }

    /** @return array<string, Operation> what this house offers, by name */
    private function operations(): array
    {
        $boot = require $this->root . '/config/boot.php';
        $config = require $this->root . '/config/app.php';
        $kernel = Kernel::boot([
            'root' => $this->root,
            'plugins' => $boot['plugins'],
            'config' => $config,
            'container' => $boot['container'],
        ]);
        $boot['container']->registerService(Kernel::class, $kernel);

        return array_column(Operations::all($kernel, $this->root), null, 'name');
    }
}
