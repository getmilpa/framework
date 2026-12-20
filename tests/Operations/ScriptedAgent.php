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

use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\ToolRuntime\Gate\ToolCallGate;
use Milpa\ToolRuntime\Gate\ToolCallRecorder;
use Milpa\ToolRuntime\ToolRegistry;

/**
 * Substitute just the call that would leave the process. Session resolution,
 * compaction and the choice of tools still run through the production code.
 * The optional gateway objects are inspected by tests that installed them.
 */
final class ScriptedAgent extends AgentOperations
{
    public string $provider;
    public string $key;
    public string $model;
    public string $prompt;
    public ?object $table = null;

    /** @var list<array<int, array<string, mixed>>> One entry per outgoing request, including an empty first history. */
    public array $histories = [];

    /** @param \Closure(string): string $reply */
    public function __construct(DIContainerInterface $container, private readonly \Closure $reply, private readonly int $steps = 1)
    {
        parent::__construct($container);
    }

    /** @param array<int, array<string, mixed>> $history */
    protected function ask(
        string $prompt,
        int $pasos,
        ToolRegistry $registry,
        string $proveedor,
        string $llave,
        string $modelo,
        callable $onStep,
        array $history = [],
        ?ToolCallGate $gate = null,
        ?object $mesa = null,
        ?ToolCallRecorder $recorder = null,
        ?object $tablero = null,
    ): string {
        $this->provider = $proveedor;
        $this->key = $llave;
        $this->model = $modelo;
        $this->prompt = $prompt;
        $this->histories[] = $history;
        $this->table = $mesa;
        for ($i = 0; $i < $this->steps; ++$i) {
            $onStep();
        }

        return ($this->reply)($prompt);
    }
}
