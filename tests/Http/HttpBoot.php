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

use PHPUnit\Framework\Assert;

/** Read a single setting from the kernel that actually served the request. */
final class HttpBoot
{
    public static function setting(string $root, string $key): ?string
    {
        $probe = <<<'PHP'
            $_SERVER['REQUEST_URI'] = '/';
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['HTTP_HOST'] = 'localhost';
            ob_start();
            require $argv[1] . '/public/index.php';
            ob_end_clean();
            $config = $kernel->container()->get(\Milpa\Runtime\Config::class);
            echo json_encode(['value' => $config->get($argv[2])], JSON_THROW_ON_ERROR);
            PHP;
        exec(escapeshellarg(\PHP_BINARY) . ' -r ' . escapeshellarg($probe) . ' -- ' . escapeshellarg($root) . ' ' . escapeshellarg($key) . ' 2>&1', $out, $code);
        Assert::assertSame(0, $code, implode("\n", $out));
        $decoded = json_decode(implode("\n", $out), true, 512, \JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);
        Assert::assertArrayHasKey('value', $decoded);

        return \is_string($decoded['value']) ? $decoded['value'] : null;
    }
}
