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

namespace App\Plugins\HelloPlugin\Controllers;

use App\Plugins\HelloPlugin\HelloPlugin;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Http\Routing\RouteResult;
use Milpa\Live\Assets\ComponentAssetOrchestrator;
use Milpa\Live\Assets\PageAssets;
use Milpa\Live\Components\BrandMarkComponent;
use Milpa\Live\Components\CodeBlockComponent;
use Milpa\Live\Theme\SafeThemeMorph;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The files the welcome page loads: its layout, the house's theme and what its components declare.
 *
 * Copy it with the page. The page names each file by its content, so a browser keeps it for good and still asks
 * again when it changes.
 */
final class HomeAssetsController
{
    public const string PREFIX = HelloPlugin::WELCOME_PREFIX;

    private const string LAYOUT = 'home.css';

    private const string THEME = 'theme.css';

    private readonly ?ThemeStore $themeStore;

    /**
     * @param ThemeStore|null  $themeStore the house's theme; null when the page keeps the design system's own
     * @param HelloPlugin|null $plugin     who knows it when the container builds this, and nobody handed one
     */
    public function __construct(?ThemeStore $themeStore = null, ?HelloPlugin $plugin = null)
    {
        $this->themeStore = $themeStore ?? $plugin?->themeStore();
    }

    /** The theme somebody saved, or null when nobody did. */
    public function theme(): ?SafeThemeMorph
    {
        return $this->themeStore?->isCustomized() === true ? $this->themeStore->current() : null;
    }

    /** The tags for the page's head, in the order the cascade needs: theme, components, layout. */
    public function tags(?SafeThemeMorph $theme): string
    {
        $components = self::components()->clientAssets(self::PREFIX);
        $styles = [
            ...($theme === null ? [] : [self::url(self::THEME, $theme->toCss())]),
            ...$components->styles,
            self::url(self::LAYOUT, self::layout()),
        ];

        return implode('', array_map(static fn (string $url): string => '<link rel="stylesheet" href="' . $url . '">', $styles))
            . implode('', array_map(static fn (string $url): string => '<script src="' . $url . '" defer></script>', $components->scripts));
    }

    /** One of those files, by its name, or a 404. */
    public function file(ServerRequestInterface $request): ResponseInterface
    {
        $route = $request->getAttribute(RouteResult::ATTRIBUTE);
        $name = $route instanceof RouteResult ? (string) ($route->parameters['file'] ?? '') : '';
        $file = match ($name) {
            self::LAYOUT => self::layout(),
            self::THEME => $this->theme()?->toCss(),
            default => null,
        };
        if ($file !== null) {
            // Kept for good only under the mark of what it says now: the bare name can change.
            $kept = ($request->getQueryParams()['v'] ?? null) === self::mark($file);

            return self::answer('text/css; charset=utf-8', $file, $kept);
        }
        $component = self::components()->files()[$name] ?? null;

        return $component === null
            ? new Response(404, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff'], 'the welcome page has no such file')
            : self::answer($component['type'], $component['body'], true);
    }

    /** What this page's components declare: read, scoped and deduplicated, each contract once. */
    private static function components(): PageAssets
    {
        return (new ComponentAssetOrchestrator())->collect([
            BrandMarkComponent::contract(),
            CodeBlockComponent::contract(),
        ]);
    }

    private static function layout(): string
    {
        return (string) file_get_contents(\dirname(__DIR__) . '/assets/' . self::LAYOUT);
    }

    private static function url(string $name, string $content): string
    {
        return self::PREFIX . '/' . $name . '?v=' . self::mark($content);
    }

    private static function mark(string $content): string
    {
        return substr(hash('sha256', $content), 0, 12);
    }

    private static function answer(string $type, string $body, bool $kept): ResponseInterface
    {
        return new Response(200, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $kept ? 'public, max-age=31536000, immutable' : 'no-cache',
        ], $body);
    }
}
