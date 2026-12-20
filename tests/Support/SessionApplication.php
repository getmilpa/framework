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

namespace App\Tests\Support;

use Milpa\AppRuntime\Console\Application;

/** Boot the real console with a private root. All paths derived from config belong to that root. */
final class SessionApplication
{
    /** @return array{texto: string, codigo: int} */
    public static function capture(Application $app, string ...$args): array
    {
        ob_start();
        try {
            $code = $app->run(['coa', ...array_values($args)]);

            return ['texto' => (string) ob_get_contents(), 'codigo' => $code];
        } finally {
            ob_end_clean();
        }
    }

    /** @param \Closure(Application): void $exercise */
    public static function run(\Closure $exercise): void
    {
        $directory = new TemporaryDirectory();

        try {
            $root = $directory->path;
            foreach (['config', 'var', 'storage'] as $subdirectory) {
                mkdir($root . '/' . $subdirectory, 0o700);
            }
            foreach (['app', 'boot', 'plugins', 'operations', 'http'] as $name) {
                $file = '/config/' . $name . '.php';
                if (!copy(\dirname(__DIR__, 2) . $file, $root . $file)) {
                    throw new \RuntimeException('Could not prepare the console configuration');
                }
            }

            $exercise(new Application($root));
        } finally {
            $directory->remove();
        }
    }
}
