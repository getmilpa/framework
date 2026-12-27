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
use PHPUnit\Framework\TestCase;

/**
 * Boot the shipped entry points in a private house. Never copy operator state
 * such as credentials, machine overlays, sessions or plugin locks. Only the
 * installed dependencies are shared. Resolve local plugins in the copy too,
 * including those that locate the root through __DIR__.
 */
abstract class IsolatedHttpTestCase extends TestCase
{
    protected string $root;

    private TemporaryDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new TemporaryDirectory();
        $this->root = $this->directory->path;
        $source = \dirname(__DIR__, 2);
        foreach (['config', 'public', '.milpa', 'storage', 'var', 'vendor'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o700);
        }
        foreach (['config/app', 'config/boot', 'config/http', 'config/plugins', 'config/operations', 'public/index', 'public/worker', 'public/router'] as $file) {
            copy($source . '/' . $file . '.php', $this->root . '/' . $file . '.php');
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isLink() && $file->isFile() && \in_array($file->getExtension(), ['php', 'css'], true)) {
                $target = $this->root . substr($file->getPathname(), \strlen($source));
                if (!is_dir(\dirname($target))) {
                    mkdir(\dirname($target), 0o700, true);
                }
                copy($file->getPathname(), $target);
            }
        }
        $autoload = var_export($source . '/vendor/autoload.php', true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\nrequire {$autoload};\n" . <<<'PHP'
            $local = new \Composer\Autoload\ClassLoader();
            $local->addPsr4('App\\', __DIR__ . '/../src');
            $local->register(true);
            PHP);
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }
}
