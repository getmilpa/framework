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

use Milpa\Live\Components\BrandMarkComponent;
use Milpa\Live\Components\CodeBlockComponent;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Contracts\Rendering\ComponentRendererInterface;
use App\Plugins\HelloPlugin\HelloPlugin;
use App\Plugins\HelloPlugin\HouseState;
use Milpa\Live\Rendering\BrandMarkHtmlRenderer;
use Milpa\Live\Rendering\CodeBlockHtmlRenderer;
use Milpa\Live\Support\DesignTokens;
use Milpa\Live\Support\Html;
use Milpa\Live\ValueObjects\ComponentContext;
use Milpa\Live\ValueObjects\RenderRequest;
use Milpa\Live\ValueObjects\RenderTarget;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * This app's only controller: proves `Milpa\Runtime\Http\RequestHandler` dispatched a real request
 * end to end. Returns a plain PSR-7 {@see Response} built with `nyholm/psr7` — the app's declared
 * PSR-7 implementation (`milpa/http` ships only the routing contracts, no concrete message classes).
 *
 * 🚨 IT COMPOSES COMPONENTS; IT DOES NOT WRITE THE HTML THEY OWN.
 *
 * The mark is `brand-mark` and every command is `code-block`, both from `milpa/live-web` — the
 * framework's own UI system (greenhouse decisions/0189). What this file still writes is the page's
 * LAYOUT and its words, which are its own; what a block of code or the house's mark looks like is
 * not, and the version of this page that decided for itself picked six hex values, two of which
 * rendered invisible in a browser (1.07:1 and 1.02:1, greenhouse decisions/0298).
 *
 * That is also why the page is worth reading as an example: the first surface anyone sees in a new
 * app is composed the way their own surfaces should be, and `components:catalogue` lists what else
 * is available to compose with.
 *
 * THE PAGE CARRIES NO `<style>` AND NO `<script>` OF ITS OWN. Its layout is `assets/home.css`, and
 * {@see HomeAssetsController} serves it with the files its components declare, so a strict
 * Content-Security-Policy lets the whole page through (greenhouse decisions/0675).
 *
 * The `$greeting` is NOT read here — {@see \App\Plugins\HelloPlugin\HelloPlugin::boot()} pulls it
 * out of `config/app.php` via `Milpa\Runtime\Config`, and this controller asks the plugin for it.
 */
final class HomeController
{
    /**
     * THE DOOR — one command, because the house knows its own state and this page does not.
     *
     * 🚨 THIS USED TO BE EIGHT NUMBERED STEPS, and the defect was not their number. It was that a page
     * cannot know what an app's next step is. It mixed three different stories into one run — meeting
     * the house (`house:start`, `list`, `capabilities`), equipping it (`capabilities:enable`,
     * `recipe:apply`) and operating it (`shell`, `serve`) — and it hardcoded an order that goes stale
     * the moment somebody switches a capability on.
     *
     * `house:start` already answers all of it, from the app's real authorities: its `next` is declared
     * as «the next real steps, in order: each {step, command, why} — every command is one this app
     * offers today», and its observable evidence is that «following the first one literally changes
     * what `house:start` answers next». So this page hands over the door and stops there. The state
     * knows, the house decides, the surface projects — and a surface that RETYPED the steps would be
     * inventing a criterion it does not own.
     *
     * Not the state panel itself, and that is measured rather than chosen: `house:start` is a read
     * (`EffectProfile::readOnly()`) but it declares `surfaces: ['cli', 'tui', 'mcp']` and NOT http,
     * because «the answer carries the app's filesystem root, and a route the ops surface publishes
     * under `expose: ['*']` answers without a principal». This page is the one surface a fresh app
     * serves with no identity at all, so projecting that answer here is a decision about what is safe
     * without a principal — not a wiring job (greenhouse decisions/0301).
     */
    private const string DOOR = 'php bin/coa house:start';

    /**
     * The three ways out, for a reader who would rather look around than be told.
     *
     * One line each, because they are not steps: they are alternatives, and numbering alternatives is
     * the defect the eight-step list had. The `--dry-run` is here on purpose and not for symmetry —
     * it teaches, in the first minute, that this house lets you ask what a change would do before
     * making it, which is the doctrine the rest of the framework is built on.
     *
     * 🚨 FOUR LABELS, FOUR CONCEPTS, AND NOT ONE OF THEM EXPLAINS ITSELF. They used to read «See what
     * it can do, AND WHAT IT COULD DO NEXT» and «Let a recipe do the first hour, PAUSING FOR YOUR
     * CONSENT» — each one describing the mechanism behind the command instead of naming what the
     * reader wants. The commands demonstrate their own mechanisms when they run; a label that promises
     * what a command will do is a promise the page has to keep in sync with a package it does not own.
     * What survives is the concept: what it knows, what a change would do, reuse, and going in.
     *
     * @var list<array{does: string, command: string}>
     */
    private const array WAYS_OUT = [
        ['does' => 'See what it can do', 'command' => 'php bin/coa capabilities'],
        ['does' => 'Preview a change', 'command' => 'php bin/coa capabilities:enable milpa/agent --dry-run'],
        // The LIST, not `recipe:apply`: applying takes a key, bubblewrap and the digest of a plan, and planning one
        // recipe is refused in a house founded on another domain. The list always runs, and prints both commands.
        ['does' => 'Pick a recipe', 'command' => 'php bin/coa recipe:list'],
        // «Work in», not «Enter»: you are already inside — the app is answering this request. What the
        // shell adds is a place to WORK, which is the concept the other three are named by too.
        ['does' => 'Work in the house', 'command' => 'php bin/coa shell'],
    ];

    /**
     * Where the house can be read and where it is published — the only two links on this page.
     *
     * Absolute and literal because they are not this app's: they are the framework's own, and an app
     * that moves does not move them. The landing is `.lat` on purpose — it is Spanish-first, which the
     * TLD earns (greenhouse decisions/0138).
     *
     * @var array<string, string>
     */
    private const array ELSEWHERE = [
        'Source' => 'https://github.com/getmilpa/framework',
        'milpa.lat' => 'https://milpa.lat',
    ];

    private readonly string $greeting;

    private readonly ?string $version;

    /** @var \Closure(): HouseState how this page asks the house where it stands, at request time */
    private readonly \Closure $state;

    /**
     * The container builds it on the first request for the page and hands it only the last two: what is not given is
     * asked of the plugin. Built by hand it needs no plugin, and says what it is given.
     *
     * @param string|null $version which `milpa/framework` this house runs, or null when nothing can say
     */
    public function __construct(
        ?string $greeting = null,
        ?string $version = null,
        // WHY A CLOSURE AND NOT THE STATE ITSELF: a worker keeps this controller from one request to the
        // next, and the state changes between them. Asked on each one, the answer is the house's of now.
        // Absent → the page renders no strip, which is what a surface with no authority should do.
        ?\Closure $state = null,
        private readonly HomeAssetsController $assets = new HomeAssetsController(),
        ?HelloPlugin $plugin = null,
    ) {
        $this->greeting = $greeting ?? $plugin?->greeting() ?? HelloPlugin::DEFAULT_GREETING;
        $this->version = $version ?? $plugin?->version();
        $this->state = $state ?? static fn (): HouseState => $plugin?->state() ?? HouseState::unasked();
    }

    /**
     * The page, as one HTML response.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $this->html());
    }

    /**
     * Renders one component with one renderer — the three-line shape every Milpa surface uses.
     *
     * @param array<string, mixed> $props
     */
    private static function compose(
        ComponentDefinitionInterface $component,
        ComponentRendererInterface $renderer,
        array $props,
        string $id,
    ): string {
        $context = new ComponentContext(componentId: $id);

        return $renderer->render($component, new RenderRequest(
            context: $context,
            props: $props,
            state: $component->mount($props, $context),
            target: RenderTarget::HTML,
        ))->output;
    }

    /** The door: one block, composed, with the copy affordance its component owns. */
    private static function door(): string
    {
        return self::compose(new CodeBlockComponent(), new CodeBlockHtmlRenderer(), ['command' => self::DOOR], 'door');
    }

    /**
     * The ways out — a command each, as a chip rather than a block.
     *
     * A `code-block` per row would give four more framed terminals equal weight to the door, and the
     * whole point of the door is that it is not one of four. These are a chip and a sentence.
     */
    private static function waysOut(): string
    {
        $renderer = new CodeBlockHtmlRenderer();
        $component = new CodeBlockComponent();
        $html = '';

        foreach (self::WAYS_OUT as $i => $way) {
            // COMPOSED, NOT A CHIP. Written as a plain `<code>` these four could be read and not
            // taken — «solo se puede copiar 1 comando, los otros se muestran pero no hay UX» — and the
            // copy affordance belongs to the component, not to a button this page would sew on. The
            // compact variant is one row, so the door keeps its weight.
            $html .= '<li><span class="does">' . $way['does'] . '</span>'
                . self::compose($component, $renderer, [
                    'command' => $way['command'],
                    // No prompt: the door carries the `$` because it is the thing being run. A listed
                    // alternative is being named, and a prompt on every row is the eight «TERMINAL»
                    // labels again.
                    'prompt' => '',
                    'compact' => true,
                ], 'way-' . ($i + 1))
                . '</li>';
        }

        return $html;
    }

    /**
     * Where the house stands, in a line — or nothing at all when nobody can say.
     *
     * Three shapes, and the third is the one this exists for:
     *
     * - NOT ASKED (no resolver wired): renders nothing. A house that was never asked must not be
     *   reported as a house with nothing.
     * - COULD NOT SAY: the authority's own sentence, marked as a problem. `Capabilities::state()` has
     *   no manifest guard — only `houseStart()` does — so a page deriving the registry itself would
     *   print «0 capabilities» as a FACT after an interrupted `composer install`. That is the defect
     *   `decisions/0307` paid to remove from the CLI, and it would have arrived here for free.
     * - KNOWN: whether it is founded, and two counts. Never the names, never the paths, never the root
     *   — {@see HouseState} carries the reasoning for each.
     */
    private function stateStrip(): string
    {
        $state = ($this->state)();
        if (!$state->known && $state->cannotSay === null) {
            return '';
        }
        if (!$state->known) {
            // Prose, for the same reason: it is on the page when it loads, not announced into it.
            return '<p class="state-unknown">'
                . htmlspecialchars($state->cannotSay ?? '', \ENT_QUOTES, 'UTF-8') . '</p>';
        }

        // A COUNT AND ITS NOUN, pluralised — «1 capabilities» is the tell of a page that renders data
        // rather than writing a sentence, and this is the first sentence anybody reads.
        $plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

        // 🚨 A LIST, BECAUSE THREE FACTS ARE A LIST — and because spans ran together when read aloud.
        // The first version was one `<p>` of three spans with the separator DRAWN rather than typed, on
        // the reasoning that a `·` between them would be announced as a word. That half was right and
        // it created the other half: `textContent` came out «Founded3 capabilities3 routes», so a
        // screen reader got no separation at all. `<li>` gives the reading separation for free and
        // announces «list, 3 items», which is what this is (greenhouse decisions/0312).
        // 🚨 NO `role="status"`, AND THE A11Y TREE IS WHY. It was there first, copied from the copy
        // button — where it is right, because «copied» IS a status. Here it made the list a LIVE
        // REGION: the tree reported `status atomic live="polite"` and the list semantics were gone, so
        // a screen reader announced a polite interruption instead of «list, 3 items». This strip never
        // changes after load; it is content, not a notification. A role that describes the element's
        // MECHANISM rather than its CONTENT is how a page ends up announcing itself.
        //
        // `role="list"` IS KEPT, AND ITS USUAL JUSTIFICATION DID NOT REPRODUCE HERE — said this way
        // round because the first version of this comment claimed it had. `list-style: none` is known
        // to drop the list role in WebKit, which is why declaring it back is the standard remedy; this
        // machine has no WebKit, so that half is INFERRED and not measured. What WAS measured, both
        // ways in the accessibility tree: Chromium keeps `list` → three `listitem` with the role and
        // without it, byte for byte. The role stays because it costs nothing and answers the engine
        // that cannot be checked from here; the claim is trimmed to what a measurement supports.
        //
        // 🚨 And the thing that fooled me twice is the INSTRUMENT: a non-verbose a11y snapshot PRUNES
        // list wrappers, so it showed three bare texts and I read that as lost semantics. The page's
        // other `<ul>` was pruned identically, which is what gave it away.
        return '<ul class="state" role="list">'
            . '<li class="state__item">' . ($state->founded ? 'Founded' : 'Not founded yet') . '</li>'
            . '<li class="state__item">' . $plural($state->capabilities, 'capability', 'capabilities') . '</li>'
            . '<li class="state__item">' . $plural($state->routes, 'route', 'routes') . '</li>'
            . '</ul>';
    }

    /** The house's own version and where to read it — nothing, when the record cannot say. */
    private function elsewhere(): string
    {
        $html = '';

        if ($this->version !== null) {
            $html .= '<span class="version">milpa/framework '
                . htmlspecialchars($this->version, \ENT_QUOTES, 'UTF-8') . '</span>';
        }

        foreach (self::ELSEWHERE as $name => $href) {
            $html .= '<a href="' . $href . '" rel="noopener noreferrer">' . $name . '</a>';
        }

        return $html;
    }

    /**
     * The design system's tags, from the authority rather than from typing.
     *
     * The three filenames used to be spelled here, a fourth time in this family, and the prefix a
     * fourth WAY — which is how `/design/` came to exist next to `/webauthn/`, `/admin/assets/` and
     * `/live/` without anyone choosing four. {@see HelloPlugin::designPrefix()} owns the prefix and
     * {@see DesignTokens::urls()} owns the filenames; this method owns neither
     * (greenhouse decisions/0308).
     */
    private static function designLinks(): string
    {
        $design = DesignTokens::urls(HelloPlugin::designPrefix());

        return '<link rel="stylesheet" href="' . $design[DesignTokens::TOKENS] . '">'
            . '<link rel="stylesheet" href="' . $design[DesignTokens::FONTS] . '">'
            . DesignTokens::iconLink($design[DesignTokens::APP_ICON]);
    }

    private function html(): string
    {
        // A worker keeps this controller across requests. Both the stamp and the URL of the CSS belong
        // to the same reading of the theme, including a change made by a separate CLI process.
        $theme = $this->assets->theme();

        return \str_replace(
            ['__HTML_ATTRIBUTES__', '__GREETING__', '__MARK__', '__STATE__', '__DOOR__', '__WAYS_OUT__', '__ELSEWHERE__', '__HEAD__'],
            [
                Html::attrs(['lang' => 'en'] + ($theme?->htmlAttributes() ?? [])),
                htmlspecialchars($this->greeting, \ENT_QUOTES, 'UTF-8'),
                // READY, not `sown`: the mark reports what the surface is doing, and this page has
                // finished doing it. A mark left growing on a page that is already painted is the
                // loader that never goes away.
                self::compose(new BrandMarkComponent(), new BrandMarkHtmlRenderer(), ['state' => 'ready'], 'mark'),
                $this->stateStrip(),
                self::door(),
                self::waysOut(),
                $this->elsewhere(),
                self::designLinks() . $this->assets->tags($theme),
            ],
            <<<'HTML'
                <!doctype html>
                <html __HTML_ATTRIBUTES__>
                <head>
                    <meta charset="utf-8">
                    <title>Milpa is running</title>
                    <meta name="viewport" content="width=device-width, initial-scale=1">
                    __HEAD__
                </head>
                <body>
                    <header class="hero">
                        __MARK__
                        <div>
                            <h1>__GREETING__</h1>
                            <p>This app is answering through the framework.</p>
                        </div>
                    </header>
                    <!-- WHERE THE HOUSE STANDS, DERIVED — the one thing a static page could never keep
                         true. It sits between the greeting and the door on purpose: it is the CONTEXT
                         that makes «ask the house where it stands» mean something, and it is state,
                         never a step. What to do about it belongs to the operation
                         (greenhouse decisions/0312). -->
                    __STATE__

                    <!-- THE PLUMBING IS DISCLOSED, NOT ANNOUNCED. It used to be the second thing a
                         newcomer read, in two paragraphs of class names, competing with the first
                         experience for the same attention. It is genuinely useful — to a developer
                         inspecting how the request was handled — and `<details>` is exactly the
                         element for something useful that nobody asked for yet: native, keyboard
                         reachable, no script. Architecture can be deep without making the first
                         screen explain all of it. -->
                    <details class="plumbing">
                        <summary>How this request was handled</summary>
                        <p>This response left <code>App\Plugins\HelloPlugin\Controllers\HomeController</code>,
                           dispatched by <code>Milpa\Runtime\Http\RequestHandler</code> over a kernel booted
                           with zero database.</p>
                        <p>The heading above came from <code>config/app.php</code>
                           (<code>app.greeting</code>), read by <code>HelloPlugin::boot()</code> through
                           <code>Milpa\Runtime\Config</code> — edit it and reload.</p>
                    </details>

                    <section class="next" aria-labelledby="start-here">
                        <h2 id="start-here">Start here</h2>
                        <!-- ONE SENTENCE. The second one said «every step it names is a command this app
                             offers today, and following one changes what it answers» — true, and it
                             explained the mechanism. If `house:start` really derives the next step from
                             the house's state then RUNNING IT demonstrates that sentence, so the page
                             was promising what the product proves (greenhouse decisions/0302). -->
                        <p>Ask the house where it stands and what comes next.</p>
                        __DOOR__
                        <!-- A HEADING AND NOT A SENTENCE. «Or look around first:» was tutorial voice,
                             and a colon makes a label sound like an instruction. It is also the label of
                             a group of four, so it is an `h3` the list points at rather than a loose
                             paragraph — the structure a screen reader needs, at no visual cost. -->
                        <h3 class="or" id="or-explore">Or explore</h3>
                        <ul class="ways-out" aria-labelledby="or-explore">__WAYS_OUT__</ul>
                    </section>
                    <footer class="elsewhere">__ELSEWHERE__</footer>
                </body>
                </html>
                HTML,
        );
    }
}
