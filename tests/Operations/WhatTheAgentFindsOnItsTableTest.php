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

namespace App\Tests\Operations;

use App\Tests\Support\OptIn;
use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Support\Operations;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What this app hands its agent, once its catalogue is filtered.
 *
 * It is asked the way anybody asks it, through the catalogue the runtime publishes. How the runtime reads a petition,
 * and what it withdraws from operations added by hand, is measured in `milpa/app-runtime`, which owns it.
 */
final class WhatTheAgentFindsOnItsTableTest extends TestCase
{
    /** The control is the same table without the filter: a verb that was never there would pass for a filtered one. */
    public function testARequestReadAsAReadIsNotOfferedWhatMutates(): void
    {
        $agent = new AgentOperations($this->kernel()->container());

        self::assertContains('plugins_disable', self::tools($agent, []));

        $reads = self::tools($agent, ['reads' => true]);
        self::assertContains('plugins_list', $reads);
        self::assertNotContains('plugins_disable', $reads);
    }

    /**
     * THE READ FILTER LEAVES THE NOTEBOOK.
     *
     * `plan` and `todo` declare `mutating: true` because they append, but to the record of the session and not to the
     * world. Without them, two tables would differ in what destroys AND in the bookkeeping, and nothing measured
     * between them could be put down to the first.
     */
    public function testTheReadFilterLeavesTheNotebookOfTheSession(): void
    {
        if (!OptIn::available(OptIn::SESSIONS, 'Milpa\EventStore\InMemoryEventStore')) {
            return;
        }

        $store = new SessionStore(new InMemoryEventStore());
        $store->start('notebook', 'a goal', AutonomyMode::Auto);
        $container = $this->kernel()->container();
        $container->registerService(SessionStore::class, $store);

        $reads = self::tools(new AgentOperations($container), ['session' => 'notebook', 'reads' => true]);

        self::assertContains('plan', $reads);
        self::assertContains('todo', $reads);
        self::assertNotContains('plugins_disable', $reads);
    }

    /**
     * THE VERBS THAT JUDGE A SESSION ARE NOT TOOLS OF WHOEVER IS JUDGED.
     *
     * `agent:answer` and `agent:mode` were in the agent's own catalogue, and the pause message gave it the exact words
     * to answer «yes» to itself, or to raise itself to `auto`: every question to a person could be answered by the
     * governed actor. Without `milpa/agent` the house does not have them, so their absence would measure nothing: the
     * control asks the house first.
     */
    public function testTheVerbsThatJudgeASessionAreNotToolsOfTheAgent(): void
    {
        if (!OptIn::available(OptIn::SESSIONS)) {
            return;
        }

        $kernel = $this->kernel();
        $house = array_map(static fn ($operation): string => $operation->name, Operations::all($kernel, $kernel->root()));
        $tools = self::tools(new AgentOperations($kernel->container()), []);

        foreach (['agent:answer' => 'agent_answer', 'agent:mode' => 'agent_mode', 'agent:discard' => 'agent_discard'] as $operation => $tool) {
            self::assertContains($operation, $house);
            self::assertNotContains($tool, $tools);
        }
        self::assertContains('agent_sessions', $tools, 'reading the sessions stays');
    }

    /**
     * The names of the tools in the catalogue the runtime answers.
     *
     * @param array<string, mixed> $input
     *
     * @return list<string>
     */
    private static function tools(AgentOperations $agent, array $input): array
    {
        $catalogue = $agent->catalogueFor($input);
        self::assertTrue($catalogue['ok'], (string) ($catalogue['error'] ?? ''));

        return array_column($catalogue['tools'], 'name');
    }

    /** A kernel of its own: these tests register a store in the container, and the shared one keeps what it is given. */
    private function kernel(): Kernel
    {
        $root = \dirname(__DIR__, 2);
        /** @var array{container: \Milpa\Interfaces\Di\DIContainerInterface, plugins: list<class-string>} $boot */
        $boot = require $root . '/config/boot.php';
        /** @var array<string, mixed> $config */
        $config = require $root . '/config/app.php';
        $kernel = Kernel::boot([
            'root' => $root,
            'plugins' => $boot['plugins'],
            'config' => $config,
            'container' => $boot['container'],
            'toolRegistry' => new ToolRegistry(new NullLogger()),
        ]);
        $boot['container']->registerService(Kernel::class, $kernel);

        return $kernel;
    }
}
