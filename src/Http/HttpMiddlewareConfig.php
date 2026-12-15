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

namespace App\Http;

use Psr\Http\Server\MiddlewareInterface;

/**
 * Reads the opt-in global PSR-15 middleware list from `config/http.php` (`'middleware' => [...]`).
 *
 * Shared by `public/index.php` and `public/worker.php` so classic and worker runtimes compose the
 * exact same HTTP pipeline with zero duplication (greenhouse decisions/0650). When `'middleware'`
 * is empty or omitted, returns `[]` so `RequestHandler` stays on its zero-allocation fast path.
 */
final class HttpMiddlewareConfig
{
    /**
     * @return list<MiddlewareInterface|class-string<MiddlewareInterface>>
     */
    public static function fromRoot(string $root): array
    {
        $file = $root . '/config/http.php';
        if (!is_file($file)) {
            return [];
        }

        $declared = require $file;
        if (!\is_array($declared) || !isset($declared['middleware'])) {
            return [];
        }

        $entries = $declared['middleware'];
        if (!\is_array($entries)) {
            throw new \InvalidArgumentException("config/http.php 'middleware' must be a list of MiddlewareInterface instances or class-strings.");
        }

        /** @var list<MiddlewareInterface|class-string<MiddlewareInterface>> $resolved */
        $resolved = [];
        foreach ($entries as $index => $entry) {
            if ($entry instanceof MiddlewareInterface) {
                $resolved[] = $entry;
                continue;
            }
            if (\is_string($entry) && $entry !== '' && class_exists($entry) && is_subclass_of($entry, MiddlewareInterface::class)) {
                /** @var class-string<MiddlewareInterface> $entry */
                $resolved[] = $entry;
                continue;
            }

            throw new \InvalidArgumentException(\sprintf(
                "config/http.php 'middleware'[%s] must be a %s instance or class-string.",
                (string) $index,
                MiddlewareInterface::class,
            ));
        }

        return $resolved;
    }
}
