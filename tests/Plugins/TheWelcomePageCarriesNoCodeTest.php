<?php

/**
 * This file is part of the Milpa framework skeleton.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/framework
 */

declare(strict_types=1);

namespace App\Tests\Plugins;

use App\Plugins\HelloPlugin\Controllers\HomeAssetsController;
use App\Plugins\HelloPlugin\Controllers\HomeController;
use App\Tests\Support\TemporaryDirectory;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\RouteResult;
use Milpa\Live\Support\StrictCspMarkup;
use Milpa\Live\Theme\SafeThemeMorph;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * A strict Content-Security-Policy drops every inline style and script, in silence: the page would answer 200 with no
 * look and dead copy buttons. So it carries none, and names files this house answers (greenhouse decisions/0675).
 */
#[CoversClass(HomeAssetsController::class)]
final class TheWelcomePageCarriesNoCodeTest extends TestCase
{
    private const string KEPT = 'public, max-age=31536000, immutable';

    private TemporaryDirectory $house;

    protected function setUp(): void
    {
        $this->house = new TemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->house->remove();
    }

    public function testAStrictPolicyHasNothingToRefuseOnIt(): void
    {
        $html = $this->page();

        self::assertSame([], StrictCspMarkup::violations($html));
        self::assertNotSame([], StrictCspMarkup::violations(str_replace('</head>', '<style>a{}</style></head>', $html)), 'and it would say so');
    }

    public function testEveryFileItNamesIsAnsweredAndMayBeKept(): void
    {
        preg_match_all('~(?:href|src)="(' . HomeAssetsController::PREFIX . '/[^"]+)"~', $this->page(), $named);
        self::assertCount(5, $named[1], 'the theme, a stylesheet for each component, one script and the layout');

        foreach ($named[1] as $url) {
            $response = $this->ask($url);
            self::assertSame(200, $response->getStatusCode(), $url);
            self::assertStringStartsWith(str_contains($url, '.js') ? 'application/javascript' : 'text/css', $response->getHeaderLine('Content-Type'), $url);
            self::assertSame(self::KEPT, $response->getHeaderLine('Cache-Control'), $url);
            self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'), $url);
            self::assertNotSame('', trim((string) $response->getBody()), $url);
        }
    }

    /** A mark that is not the content's is an old page's: it gets what the file says today, and asks again next time. */
    public function testWhatCanChangeIsNotKeptWithoutItsOwnMark(): void
    {
        foreach (['home.css', 'theme.css'] as $file) {
            foreach (['', '?v=', '?v=000000000000', '?v[]=1'] as $mark) {
                $response = $this->ask(HomeAssetsController::PREFIX . '/' . $file . $mark);
                self::assertSame([200, 'no-cache'], [$response->getStatusCode(), $response->getHeaderLine('Cache-Control')], $file . $mark);
            }
        }
    }

    public function testNothingElseIsServed(): void
    {
        foreach (['', 'home', 'HomeController.php', '../home.css', '..%2Fhome.css', 'code-block.000000000000.js'] as $name) {
            $response = $this->ask(HomeAssetsController::PREFIX . '/' . $name);
            self::assertSame([404, 'nosniff'], [$response->getStatusCode(), $response->getHeaderLine('X-Content-Type-Options')], $name);
        }
        self::assertSame(404, (new HomeAssetsController())->file($this->request(HomeAssetsController::PREFIX . '/theme.css'))->getStatusCode(), 'no theme');
        self::assertSame(404, (new HomeAssetsController())->file(new ServerRequest('GET', '/welcome/home.css'))->getStatusCode(), 'no route');
    }

    private function assets(): HomeAssetsController
    {
        $store = ThemeStore::forRoot($this->house->path);
        $store->save(new SafeThemeMorph(mode: 'light'));

        return new HomeAssetsController($store);
    }

    private function page(): string
    {
        return (string) (new HomeController('Milpa is running', assets: $this->assets()))->index(new ServerRequest('GET', '/'))->getBody();
    }

    private function ask(string $url): ResponseInterface
    {
        return $this->assets()->file($this->request($url));
    }

    /** A request as the router leaves it: the name rides in the RouteResult. */
    private function request(string $url): ServerRequest
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $name = substr((string) parse_url($url, \PHP_URL_PATH), \strlen(HomeAssetsController::PREFIX) + 1);

        return (new ServerRequest('GET', $url))->withQueryParams($query)->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched(
            new Route(path: HomeAssetsController::PREFIX . '/{file}', methods: HttpMethod::GET, name: 'home.asset', handler: null),
            ['file' => $name],
        ));
    }
}
