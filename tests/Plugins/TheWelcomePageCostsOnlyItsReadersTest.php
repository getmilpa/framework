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

namespace App\Tests\Plugins;

use App\Plugins\HelloPlugin\Controllers\DesignController;
use App\Plugins\HelloPlugin\Controllers\HomeAssetsController;
use App\Plugins\HelloPlugin\Controllers\HomeController;
use App\Plugins\HelloPlugin\HelloPlugin;
use App\Plugins\HelloPlugin\HouseState;
use App\Tests\Http\IsolatedHttpTestCase;
use Milpa\AppRuntime\Framework\FrameworkStamp;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Container\DIContainer;
use Milpa\Live\Support\DesignTokens;
use Milpa\Live\Theme\SafeThemeMorph;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A plugin boots on every request, whoever answers it. This one used to build its page there, so an operation that never
 * shows it loaded the page's classes too, and each release added one more.
 */
#[CoversClass(HelloPlugin::class)]
final class TheWelcomePageCostsOnlyItsReadersTest extends IsolatedHttpTestCase
{
    public function testAnotherRequestLoadsNothingOfThePage(): void
    {
        $probe = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            $kernel = \Milpa\AppRuntime\Support\AppKernel::boot($argv[1]);
            $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
            $handler = \Milpa\AppRuntime\Support\AppKernel::httpHandler($kernel, $factory);
            foreach (json_decode($argv[2]) as $path) {
                $status = $handler->handle($factory->createServerRequest('GET', 'http://localhost' . $path))->getStatusCode();
                $seen[] = [$status, array_values(array_filter(json_decode($argv[3]), static fn (string $class): bool => class_exists($class, false)))];
            }
            echo json_encode($seen, JSON_THROW_ON_ERROR);
            PHP;
        $page = [HomeController::class, HomeAssetsController::class, ThemeStore::class, FrameworkStamp::class];
        $paths = ['/nobody-answers-this', DesignTokens::urls(HelloPlugin::designPrefix())[DesignTokens::TOKENS], '/'];
        $command = [\PHP_BINARY, '-r', $probe, '--', $this->root, json_encode($paths, \JSON_THROW_ON_ERROR), json_encode([DesignController::class, ...$page], \JSON_THROW_ON_ERROR)];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $said, $exit);
        self::assertSame(0, $exit, implode("\n", $said));

        self::assertSame([
            [404, []],
            [200, [DesignController::class]],
            [200, [DesignController::class, ...$page]],
        ], json_decode(implode("\n", $said), true, 512, \JSON_THROW_ON_ERROR), 'and the page itself, asked last, does load them');
    }

    /** Built that late, the page still says where the house stands: what `house:start` answers, asked on each request. */
    public function testThePageStillAsksTheHouseWhereItStands(): void
    {
        $factory = new Psr17Factory();
        $kernel = AppKernel::boot($this->root);
        $page = (string) AppKernel::httpHandler($kernel, $factory)->handle($factory->createServerRequest('GET', 'http://localhost/'))->getBody();
        $house = HouseState::fromAnswer((new AgentOperations($kernel->container()))->houseStart());

        self::assertTrue($house->known || $house->cannotSay !== null, 'control: the house has something to say');
        self::assertStringContainsString($house->known ? '<ul class="state"' : '<p class="state-unknown">', $page);
    }

    /** The page's files are asked for in their own requests, and there no page was built first. */
    public function testItsFilesDoNotNeedThePageToBeAskedFirst(): void
    {
        $theme = new SafeThemeMorph(mode: 'light', contrast: 'high');
        ThemeStore::forRoot($this->root)->save($theme);
        $factory = new Psr17Factory();
        $handler = AppKernel::httpHandler(AppKernel::boot($this->root), $factory);

        $response = $handler->handle($factory->createServerRequest('GET', 'http://localhost' . HomeAssetsController::PREFIX . '/theme.css'));

        self::assertSame([200, $theme->toCss()], [$response->getStatusCode(), (string) $response->getBody()]);
    }

    public function testThePageLinksItsFilesWhereThePluginRoutesThem(): void
    {
        $paths = array_column((new HelloPlugin(new DIContainer()))->routes(), 'path', 'name');

        self::assertSame(HomeAssetsController::PREFIX . '/{file}', $paths['home.asset'] ?? null);
    }
}
