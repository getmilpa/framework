<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/framework
 */

declare(strict_types=1);

namespace App\Tests\Boot;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The compatibility entry point must work when included from a scope without a global argument list. */
final class McpEntryPointTest extends TestCase
{
    #[TestWith(['$_SERVER["argv"] = ["wrapper", "--help"];'], 'standard arguments')]
    #[TestWith(['$_SERVER["argv"] = [null, "--help"];'], 'missing script name')]
    public function testServerArgumentsReachTheConsoleWithoutTheArgvVariable(string $setup): void
    {
        [$exit, $output, $errors] = $this->runEntryPoint($setup);
        self::assertSame(0, $exit, $errors);
        // One runtime answers --help with the whole catalogue, a later one with the help of this command alone.
        self::assertMatchesRegularExpression('~plugins:list|^Usage: php bin/coa mcp~', $output);
    }

    #[TestWith(['unset($_SERVER["argv"]);'], 'missing arguments')]
    #[TestWith(['$_SERVER["argv"] = "invalid";'], 'invalid argument list')]
    #[TestWith(['$_SERVER["argv"] = [null, 7];'], 'non-string arguments')]
    public function testInvalidArgumentsLeaveProtocolOutputEmptyAtEndOfInput(string $setup): void
    {
        [$exit, $output, $errors] = $this->runEntryPoint($setup);
        self::assertSame('', $output);
        // A house without milpa/mcp-server serves nothing. A runtime up to 0.251.2 says so and exits 0; a later one exits 1.
        self::assertContains($exit, str_contains($errors, 'MCP surface not enabled') ? [0, 1] : [0], $errors);
    }

    /** @return array{int, string, string} the exit code, what it printed and what it said on the error channel */
    private function runEntryPoint(string $setup): array
    {
        $process = \proc_open(
            [\PHP_BINARY, '-r', 'unset($argv); ' . $setup . ' require "bin/mcp-server.php";'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 2),
        );
        self::assertIsResource($process);
        \fclose($pipes[0]);
        $output = (string) \stream_get_contents($pipes[1]);
        $errors = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        $exit = \proc_close($process);
        self::assertStringNotContainsString('Warning', $errors);
        self::assertStringNotContainsString('Deprecated', $errors);

        return [$exit, $output, $errors];
    }
}
