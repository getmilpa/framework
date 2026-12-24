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

use App\Plugins\HelloPlugin\Controllers\HomeController;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Live\Theme\SafeThemeMorph;
use Nyholm\Psr7\Factory\Psr17Factory;

/** The writer and the worker share a house, but never a cached theme. */
final class WelcomePageThemeTest extends IsolatedHttpTestCase
{
    public function testTheNextGetSeesBothSaveAndResetWithoutRebooting(): void
    {
        $kernel = AppKernel::boot($this->root);
        $controller = $kernel->container()->get(HomeController::class);
        $factory = new Psr17Factory();
        $handler = AppKernel::httpHandler($kernel, $factory);
        $get = static function () use ($handler, $factory): string {
            $response = $handler->handle($factory->createServerRequest('GET', 'http://localhost/'));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));

            return (string) $response->getBody();
        };

        $store = ThemeStore::forRoot($this->root);
        $plain = $get();
        self::assertStringContainsString('<html lang="en">', $plain);
        self::assertStringNotContainsString('milpa-theme-morph', $plain);
        self::assertFalse($store->isCustomized());

        $light = new SafeThemeMorph(mode: 'light', contrast: 'high');
        $store->save($light);
        $page = $get();
        self::assertMatchesRegularExpression('/<html [^>]*data-theme="light"[^>]*>/', $page);
        self::assertStringContainsString('<style id="milpa-theme-morph">' . $light->toCss() . '</style>', $page);

        self::assertTrue($store->reset());
        self::assertSame($plain, $get());
        self::assertSame($controller, $kernel->container()->get(HomeController::class));
    }
}
