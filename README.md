<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# milpa/framework

The `composer create-project` starting point for a Milpa app: a runtime where **every capability is a
declared Operation**, reachable from the terminal, from MCP and from a TUI at once.

No database. No web framework. No command framework. What you get is a substrate an agent can
operate, and a plugin system to grow it.

```bash
php -r 'if (!extension_loaded("sodium")) { fwrite(STDERR, "Install ext-sodium first\n"); exit(1); }' &&
composer create-project "milpa/framework:>=0.65.2" my-app
cd my-app
php bin/coa
```

It needs PHP 8.3 or newer with the `sodium` extension; [What the machine needs](#what-the-machine-needs) has the rest.

To see it in a browser, start the server and open `http://localhost:8000/`:

```bash
php bin/coa serve
```

Without `pcntl` that prints the command to run instead. By hand it is `php -S 127.0.0.1:8000 -t public public/router.php`:
the router matters, because the CSS under `/design/` is a route and not a file, and PHP 8.3 answers 404 for it without one.

Run `php bin/coa house:start` for the house's current state and next steps. Enabling a capability
requires `--sign`, which authorizes that exact call with your key. Preview it with `--dry-run`:

```bash
php bin/coa capabilities:enable milpa/mcp-server --dry-run
php bin/coa capabilities:enable milpa/mcp-server --sign
```

New to the words? **[GUIDE.md](GUIDE.md)** takes a new house to a steady one, one command per step, naming
operations, signing, the constitution, capabilities, trials, seats and grants in the order you meet them.

## What the machine needs

| | what for | without it |
|---|---|---|
| PHP 8.3 or newer, with `sodium` | installing and running the house | Composer does not install it |
| Composer | creating the house, and every capability you enable later | there is no house |
| `gpg` with a key that can sign | every command with `--sign` ([Your key](#your-key)) | you can read and preview, and change nothing |
| `bwrap`, on Linux | trying a change confined before it lands ([bubblewrap](#bubblewrap-what-confines-a-change)) | no capability is enabled, and no recipe finishes |

The first line at the top of this page asks for `sodium` before anything is written. Without the extension it says so, fails, and
its `&&` keeps Composer from running. Keep the version range of the second one: a bare `milpa/framework` lets Composer fall back to an
older release and stop halfway, which leaves a folder with no `vendor/`. If that happened, enable the extension, delete
that folder and create the house again.

## What `coa` is

`coa` does not implement any command. It boots the kernel, collects the operations that packages and
plugins declared, projects them onto the terminal and runs one:

```
coa — the runtime of this app. Every command is a declared operation.

They read:
  capabilities          What this app can do today, and the command that grows it
  foundation            What this app is — or, if not founded yet, how it becomes something
  plugins:list          List every installed plugin with its version, type and whether it boots.
  …

They change something:
  capabilities:enable   Install an opt-in capability by name — one step instead of three
  plugins:disable       Turn a plugin off without removing it or its data.
  plugins:enable        Turn a plugin on: it boots from the next request or command.
  …
```

That listing is **derived**, not written. Install a plugin that declares operations and they appear —
in `coa`, in the MCP tool registry, and in a TUI — with no edit to any file of this app.

## The one idea

A capability is declared **once**, as an `Operation`: a name, a description, an input schema, a
handler, and whether it mutates.

```php
new Operation(
    name: 'backup_create',
    description: 'Take a backup of the data directory',
    handler: [BackupHandler::class, 'create'],
    inputSchema: ['type' => 'object', 'properties' => [
        'label' => ['type' => 'string', 'description' => 'How to name it'],
    ]],
    mutating: true,
    requiresConfirmation: true,
);
```

Return it from a plugin's `operations()` and you are done: [GUIDE.md](GUIDE.md#an-operation-of-your-own) has a whole
plugin to copy. A **projector** turns that declaration
into each surface's own shape — a command, an MCP tool, a TUI form — and a **renderer** materialises
it. Neither of them is something you write.

The corollary is the point: you never write the same capability twice, and you cannot have a
capability that the terminal offers and an agent cannot reach.

## Where you might be coming from

| If you know | You'll recognize | What's different |
|---|---|---|
| **Laravel** | One CLI dispatcher (`bin/coa`), scaffolding (`make`), migrations, and jobs | No facades, no ActiveRecord, no package auto-discovery: every capability is an explicit `Operation`, dependencies are injected, and lasting changes demand `--sign` |
| **Symfony** | Explicit DI, PHP attributes, typed services, and explicit HTTP routing | PSR-7/PSR-15 HTTP instead of `HttpKernel`, no bundle auto-wiring or YAML config graphs: what boots lives in `config/plugins.php`, what reaches HTTP lives in `config/http.php`, and one declaration projects to CLI, HTTP, MCP, and TUI |
| **Plain PHP / PSR microservices** | Explicit PSR-7/PSR-15 middleware, small opt-in libraries, and zero hidden globals | One operation contract replaces separate CLI scripts, controllers, and MCP wrappers, with an effect profile enforced before the handler runs and an audit trail on every outcome |

Ask the house itself to translate idioms — `coa rosetta` ships in `milpa/devtools`, inspects what
this house already has installed, and prints the exact `capabilities:enable` command for anything
missing:

```bash
php bin/coa capabilities:enable milpa/devtools --sign
php bin/coa rosetta --from=laravel
php bin/coa rosetta --from=symfony --topic=auth
php bin/coa rosetta --topic=eloquent
```

## The same operation, on four surfaces

A claim like that is cheap, so here is the whole of it on one install. `plugins.list` is declared
once, by the plugin-management plugin a newborn app already boots. Nobody wrote a controller, a
route, an MCP tool or a form for it. Output is trimmed to four fields for width and otherwise
untouched.

**Terminal** — a bare `composer create-project`, nothing else installed:

```console
$ php bin/coa plugins:list --json
{"ok":true,"result":{"plugins":[{"name":"HelloPlugin","version":"0.1.0","type":"Web","enabled":true}]}}
```

**MCP** — after `composer require milpa/mcp-server`, speak JSON-RPC to `php bin/coa mcp` (`bin/mcp-server.php` hands
to it). It serves the kernel of NOW: install, promote or disable a plugin, or write config, and the next call sees it
— no restart, and a client that honors `notifications/tools/list_changed` is told when the tools moved:

```console
$ … | php bin/coa mcp
{"jsonrpc":"2.0","result":{"content":[{"type":"text",
 "text":"{\"success\":true,\"data\":{\"plugins\":[{\"name\":\"HelloPlugin\",\"version\":\"0.1.0\",…}]}}"}]}}
```

**HTTP** — name it in `config/http.php`, which serves nothing until you do:

```php
return ['expose' => ['plugins.list']];   //  →  GET /plugins
```

```console
$ curl -s localhost:8000/plugins
{"error":"[MILPA_UNAUTHENTICATED] … before calling a scope-protected route"}      # 401
```

That 401 is the surface working rather than failing. To get past it you need an identity, which is
its own opt-in — `composer require milpa/auth milpa/data`, and `token:*` appears:

```console
$ php bin/coa token:new --actor=demo --scopes=plugins:read --sign
$ curl -s -H "Authorization: Bearer $TOKEN" localhost:8000/plugins
{"plugins":[{"name":"HelloPlugin","version":"0.1.0","type":"Web","enabled":true}]}   # 200
```

A token holding the wrong scope answers `403` naming the scope it wanted. Neither the operation nor
the plugin knows any of it happened.

**TUI** — `php bin/coa shell`, every operation on one screen, this one among them.

One `new Operation(...)`, four answers. The envelope differs because each surface has its own — a
CLI result, an MCP content block, a bare HTTP body — and the payload underneath is the same object.

What a surface *may* show stays a decision, and it is declared where the capability is:
`Operation::supportsSurface()` reads a `surfaces:` argument that every projector consults, and the
TUI's own screen consults it too, so an operation kept off a surface is absent from it rather than
merely hidden. `plugins:disable-unsafe` declares `['cli']` because recovering a host is work for
whoever holds the terminal; the `agent` and `token:*` operations declare the same, and neither
exists at all until its capability is installed.

`config/http.php` starts empty for a different reason and it applies to every operation, not to
three: `coa` and MCP run on the machine of whoever invokes them, while a route can be called by
anyone who reaches the server. Exposing an operation to the network is a decision someone should be
able to read in a diff.

## Consent is part of the declaration

`mutating` says the operation changes something. `requiresConfirmation` says the change cannot be
undone, and on the terminal that means a **signature over this exact call** — the operation, these
arguments, this host:

```
$ coa plugins:remove SomePlugin
This operation mutates and needs your authorization. Re-run with --sign.

  --sign signs THIS call — the operation, these arguments, this host — with your
  key. The authorization cannot be presented for a different target, which is
  what a confirmation flag could never promise.
```

The declaration travels with the operation, so every surface applies the same rule. It is not a flag
the terminal invented.

## Your key

`--sign` asks the `gpg` on your machine to sign the call. A new house asks for it early — founding the
house and enabling any capability both sign — so the first thing a new machine needs is a key that can
sign. If `gpg --list-secret-keys` prints nothing, create one once:

```bash
gpg --quick-gen-key 'Your Name <you@example.com>' ed25519 sign never
```

gpg asks for a passphrase; a hardware key (a YubiKey) works the same way. Without a usable key, `--sign`
refuses and says which case it met — no key in the keyring it read (and which keyring that was), a key
that could sign but whose prompt was declined, or no `gpg` at all — and what to do about it:

```console
$ php bin/coa capabilities:enable milpa/ai-gateway --sign
✗ Nothing was signed, so nothing was authorized.
  No key that can sign is in the keyring this terminal reads (/home/you/.gnupg).
  Create one once, then run the same command again:
    gpg --quick-gen-key 'Your Name <you@example.com>' ed25519 sign never
  If your key lives in another keyring, set GNUPGHOME to it. A resident signs with a keyring of its own.
```

**A resident agent signs with a key of its own, never with yours.** Its signature is what the house
holds it to, so it lives in a separate keyring. Create it once per machine, without a passphrase (the
resident does not type one), and put `GNUPGHOME` in front of every command the resident runs:

```bash
mkdir -m 700 "$HOME/.gnupg-resident"
GNUPGHOME="$HOME/.gnupg-resident" gpg --batch --passphrase '' --quick-gen-key 'resident <resident@localhost>' ed25519 sign never
GNUPGHOME="$HOME/.gnupg-resident" php bin/coa identity:accept --invite=… --sign   # the line the panel shows when you give it a seat
```

## bubblewrap: what confines a change

`capabilities:enable` boots the house with the new package **before** installing it, and the agent works on a copy of
the house. Both run what nobody has reviewed yet, so both run inside [bubblewrap](https://github.com/containers/bubblewrap)
(`bwrap`), a small Linux tool that starts a process in namespaces of its own: no network, the machine mounted read-only,
and your `.env` and your keyring out of its sight.

```bash
sudo apt install bubblewrap      # Debian, Ubuntu
sudo dnf install bubblewrap      # Fedora
sudo pacman -S bubblewrap        # Arch
apk add bubblewrap               # Alpine
```

Installed is not enough: the system has to let it make a namespace. This prints `can confine` when it does:

```bash
bwrap --unshare-user --unshare-net --unshare-pid --ro-bind / / true && echo "can confine"
```

Docker's default seccomp profile refuses it, and so do hosts that restrict unprivileged user namespaces. In a container,
`--security-opt seccomp=unconfined` lets it through; that also loosens the container itself, so decide it knowingly.

**Without it**, reading, previewing and founding work as usual, and the rest says so instead of pretending:

- `capabilities:enable`, `coa update` and `coa repair` refuse before writing anything. A person can accept an unconfined
  boot by naming the risk, `--accept-unconfined="<the risk you accept>"`, and only on the console.
- A recipe founds the house and stops at its first capability. Where `bwrap` works, plan it again: it goes on from there.
- The agent has no copy to work on: a change it asks for runs, once allowed, in the house itself. To refuse those
  changes instead, run `php bin/coa config:set agent.requireConfinement true --sign`.

**On macOS there is no `bwrap`**, and the house has no other way to confine there: everything under «without it» applies.
Run the house in a Linux virtual machine or container that can make a namespace. Milpa has not been measured on a Mac.

## Recipes

A recipe is a file in `recipes/` that founds a new house on a domain, enables the capabilities it needs and scaffolds its
first plugin. Listing and planning are free: they write nothing and need no key.

```bash
php bin/coa recipe:list
php bin/coa recipe:plan --recipe=notes
```

The plan ends with the command that applies it, `next`. Copy it whole: the digest ties your signature to that exact plan.

```bash
php bin/coa recipe:apply --recipe=notes --plan=<digest> --sign
```

Applying needs a [key that can sign](#your-key), [bubblewrap](#bubblewrap-what-confines-a-change) and the network, for
Composer. It also needs a house that is not founded yet, or founded on that same recipe: on another domain, the plan
answers `foundation_incompatible`. Without `--plan` the recipe runs step by step and pauses for your consent, and those
pauses are kept by `milpa/agent`, which a new house does not have.

Each recipe says which `kind` it is, in the list and in the plan:

| Kind | Recipes | What is there when it ends |
|---|---|---|
| `starter` | `notes`, `web-forms-live` | something that works: with `php bin/coa serve`, `notes` answers `GET /notes` with JSON, and `web-forms-live` serves a form at `/contacts` |
| `scaffold` | `api-sql-auth`, `saas-multitenant`, `worker-jobs` | the structure, registered, with parts to write: an operation answers `not implemented` until you fill it with `php bin/coa implement` |

## Two screens

```bash
php bin/coa shell    # everything this app can do, navigable — and runnable
php bin/coa chat     # a conversation with the agent
```

`shell` lists the operations grouped by whether they read or change something, opens one with Enter,
lets you fill its fields and runs it — the same coercion and the same verdict the CLI uses. An
operation that demands a **signature** is not run from there: a signature names *this* call and is
produced with a key that lives outside the screen, so the form refuses and prints the exact
`coa … --sign` line instead. `Esc` goes back.

Neither is an operation, and neither pretends to be: an operation runs with what it was given and
answers. These converse. Piped or in CI they print one frame and exit — whether there is a terminal
is a fact of the destination, not of the screen.

## The agent

A new house has **no** `coa agent`: running it answers `no such command «agent»`. The agent is two
opt-ins — `milpa/ai-gateway` ships the loop that alternates model ↔ tools, `milpa/agent` the sessions it
runs in — and `coa agent` is the line that calls them. What it hands the model is not a separate
catalogue: it is **this app's operations**, the same ones an MCP client sees.

```bash
php bin/coa capabilities:enable milpa/ai-gateway --sign
php bin/coa capabilities:enable milpa/agent --sign

export ANTHROPIC_API_KEY=...      # or OPENAI_API_KEY
php bin/coa agent "which plugins are on, and would enabling the other one resolve?" --sign
```

A run can change the house, so it is signed like any other lasting change; an unsigned `coa agent`
is refused before any model is asked. Without a key it says so and stops. There is no demo mode: an agent that answers something plausible
without having called anything teaches you to trust answers nobody produced. The answer comes back
with how many steps it took and how many tools it had, because "the agent replied" does not
distinguish using your app from replying from memory.

**Your own model works too.** Point it at anything OpenAI-compatible — an Ollama on your LAN, a
vLLM, a proxy — and no token leaves the building:

```bash
export MILPA_AGENT_BASE_URL=http://model.example:11434 # the endpoint's root, without /v1
export MILPA_AGENT_API_KEY=...                       # if the endpoint asks for a key
export MILPA_AGENT_BASIC_AUTH=user:pass              # if it sits behind basic auth instead
export MILPA_AGENT_MODEL=qwen3-coder:30b
php bin/coa agent "which plugins are on?" --sign
```

A declared endpoint wins over any provider key sitting in the environment: whoever pointed their
agent at a local model does not want a forgotten `ANTHROPIC_API_KEY` sending it elsewhere — and
billing them. For the same reason the endpoint is sent **`MILPA_AGENT_API_KEY` and nothing else**:
`OPENAI_API_KEY` is a secret for OpenAI, and the house never hands it to whatever host
`MILPA_AGENT_BASE_URL` names, even when that host speaks OpenAI's protocol. An endpoint that wants a key
and gets none answers 401, and the run says which variable to set.

It is a **terminal** operation only. An agent running over HTTP with the server's credentials is a
different decision, and this template does not take it for you.

### The agent is governed, and 0.13 closed the loop that measurement demanded

Three authorities sit between the model and your app, each answering exactly one question:

- **The floor** (`SessionPolicy`): does this need permission or a signature? No autonomy mode
  skips a signature.
- **The intent contract** (ADR-0044): does a concrete operation even exist yet? An operation that
  declares `namedTarget` gets enforced **before** the permission policy — `auto` waives asking
  permission, not understanding what was asked. An unnamed target pauses the session with a formal
  question that carries the operation and its arguments; the human's *yes* names that target and
  only that target.
- **The second opinion** (`agent.secondOpinion` in `config/app.php`): does this concrete call go
  beyond what was asked? Its denial removes the option from the session's table and the loop
  continues with a different world.

And one rule that keeps all of it honest: **operations that adjudicate sessions are not tools of
the adjudicated**. `agent:answer` and `agent:mode` exist so a human governs the agent — they are
filtered out of the agent's own catalogue, because an agent that can answer its own pause or raise
its own autonomy is not governed; it is narrating governance.

When `agent.conditionalCatalog` is on, the run's result also says what the classifier decided
(`classifier: reads|changes|no-verdict|unreachable`) — the same reason `compacted` is reported:
anything that silently changes what the model sees, gets said.

## Serving operations over HTTP

The fourth surface. `config/http.php` names which operations get a route — and it is **empty**:

```php
return ['expose' => ['plugins.list']];   //  →  GET /plugins
```

`coa` and MCP run on the machine of whoever invokes them; an HTTP route can be called by anyone who
reaches the server. Exposing everything by default would turn installing a plugin into publishing an
API nobody decided on. Same doctrine as `config/plugins.php`: what runs is a versioned decision.

A [public form](GUIDE.md#a-public-form-for-an-operation) can use the same operation's input schema
while you keep the API closed.

### The browser runs only what this house serves

Every answer carries a strict `Content-Security-Policy`, from the first entry of `middleware` in `config/http.php`:

```
default-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self'; object-src 'none'; frame-ancestors 'self'; …
```

No inline script, no inline style, no `eval`, no nonce. **A page of yours with a `<script>` or a `style=""` in its markup
answers 200 and does nothing**: the browser drops them and says so only in its console. Serve them as files, the way
`src/Plugins/HelloPlugin/Controllers/HomeAssetsController.php` does for the welcome page, and check a page you render
with `Milpa\Live\Support\StrictCspMarkup::violations($html)`. To load from somewhere else, such as a CDN, an image host
or a Mercure hub on another origin, name it there with `withAddedSources()`. The comment in `config/http.php` has an example.

### Identity, so the protected ones can be served too

Most operations worth exposing declare `scopes` — all twelve `plugins.*` do. This app wires the three
pieces that make them servable, in `config/boot.php` through `App\Http\IdentityWiring`:

1. a **token store** (`milpa/data`, file-backed by default — change the driver in `config/app.php`),
2. a **verifier** that turns `Authorization: Bearer …` into an actor with scopes,
3. a **policy** (`milpa/auth`) that decides whether that actor may run *this* operation.

Each is gated by the package it is made of, and by nothing else: the policy comes with `milpa/auth`
alone; the store and the verifier with `milpa/data`. So a house with a passkey door and no token store
still has a policy — and the passkey session, registered as the container's `AuthContextFactory`, is
the auth chain that policy asks for (greenhouse decisions/0208). A house with `milpa/auth` and
neither boots too; a scoped operation over HTTP then answers a `500` that names what is missing.

Mint a token, expose the operation, call it:

```bash
php bin/coa token:new ci --scopes=plugins:read --sign
#  token: 6e59b6a4…      ← shown once; only its hash is stored
```

The token is **opaque**: 64 hex characters of random bytes. It is not a JWT — there is nothing in it
to decode. Who it belongs to and what it may do live in this house, under the token's hash, and
`token:revoke` takes effect because of that.

```php
// config/http.php
return ['expose' => ['plugins.list']];
```

```bash
curl -H "Authorization: Bearer 6e59b6a4…" localhost:8000/plugins   # 200
curl localhost:8000/plugins                                        # 401 MILPA_AUTH_CONTEXT_MISSING
```

A token with the wrong scopes gets a 403 that names what was missing. `token:list` never prints the
secret or its hash, `token:revoke` takes effect on the next request, and the three token operations
are **terminal-only**: whoever can mint a token can mint one with every scope.

Remove the two `IdentityWiring` lines from `config/boot.php` and the app still runs whole over the
terminal and MCP — it just cannot expose anything that declares scopes, and the boot says so.

### What an operation must declare to be served — and why a read got a 428

An operation reaches HTTP through one chain:

```
AuthenticateMiddleware  →  PasskeySessionMiddleware  →  (your app middlewares)  →  RequestHandler  →  HttpProjector
```

`AuthenticateMiddleware` (from `milpa/auth`) turns `Authorization: Bearer …` into a verified actor and
leaves it on the request; `PasskeySessionMiddleware` (from `milpa/app-runtime`, present once the
passkey door is wired) does the same for the passkey session cookie; `RequestHandler` resolves the
route and runs the operation; `HttpProjector` (from `milpa/console`) coerces the input against the
operation's schema and shapes the response. The two identity slots are composed by
`App\Http\IdentityChain` (`src/Http/IdentityChain.php`) from what the container holds — a fresh app
holds neither and runs the bare handler. A middleware of your own hooks **in `public/index.php`**, as
the handler the chain ends in — a PSR-15 middleware is not a handler, so wrap it in one:

```php
// public/index.php — a custom middleware sits between identity and the handler
$yours = new YourMiddleware(/* … */);                    // Psr\Http\Server\MiddlewareInterface
$response = IdentityChain::fromContainer($kernel->container())->handle(
    $request,
    new class ($yours, $handler) implements RequestHandlerInterface {
        public function __construct(private readonly MiddlewareInterface $m, private readonly RequestHandlerInterface $next) {}
        public function handle(ServerRequestInterface $r): ResponseInterface { return $this->m->process($r, $this->next); }
    },
);
// YourMiddleware::process($request, $next) does its work, then $next->handle($request)
```

**The passkey session is a principal of the operations surface** (greenhouse decisions/0208). A
browser signed in through `/webauthn/signin` calls the same operations a Bearer does — `POST /agent`
included — with no token to paste. Three rules keep that honest: the Bearer goes *first*, and the
session yields to whatever it decided (a rejected token is never laundered by a cookie); a session
whose enrollment was revoked is destroyed on the spot, exactly as the panel gate does; and on a
mutating request (`POST`, `PUT`, `PATCH`, `DELETE`) the cookie counts only when the body is
`application/json` and, if the browser sends `Sec-Fetch-Site`, it says `same-origin` or `none` — a
cross-site form post arrives anonymous and the operation's policy answers. Driving the agent needs
the `agent:run` scope on either principal: `token:new --scopes=agent:run` or a passkey enrolled with
`--scopes=agent:run`.

**The one thing that is not optional: an `EffectProfile`.** Consent is decided by
`Consent::demanded($operation, $arguments)`, and it reads the operation's effect *ceiling*. An
operation that declares **no** `EffectProfile` has an *unknown* ceiling — and unknown is the
**highest** weight, not the lowest (an effect nobody classified must be treated as the worst case).
So an unclassified operation demands consent on **every** call, and a plain read served over HTTP
answers **428 Precondition Required** where you expected a 200. This is the seam `app-docentes`
hit first: `sync_pull`, a read, returned 428 until it declared its effects.

Declare them. A read says so, and is served without ceremony:

```php
use Milpa\Command\Effect\EffectProfile;

new Operation(
    name: 'sync.pull',
    effects: EffectProfile::readOnly(),   // no mutation, no consent, served straight
    handler: /* … */,
);
```

A write declares what it actually does, and consent applies by policy, not by accident:

```php
use Milpa\Command\Effect\{EffectProfile, Mutation, Externality, Reversibility, Authority, Subject};

new Operation(
    name: 'sync.push',
    effects: new EffectProfile(
        mutation: Mutation::Persistent,      // it writes
        externality: Externality::None,      // nothing leaves the app
        reversibility: Reversibility::Compensatable,
        authority: Authority::WriteAsUser,
        subject: Subject::Data,
    ),
    handler: /* … */,
);
```

The rule to carry: **an operation with no `EffectProfile` is not "harmless by default" — it is
"worst-case by default."** Declaring `readOnly()` is how a read earns its 200.

### Plugins that open connections: `boot()` runs on the caller's machine

`coa` and MCP run in-process on the machine of whoever invokes them, with no server between. That
promise has a sharp edge: a plugin's `boot()` runs on **every** invocation, including `coa list` and
every MCP handshake. A `boot()` that opens a database connection (Doctrine, PDO, a socket) makes
`coa` itself fail to start when that database is unreachable — the app becomes unrunnable from the
terminal because of a dependency the terminal never needed.

Keep `boot()` about **wiring, not connecting**. `registerService($id, Class::class)` with a
**class-string** is already lazy — the container instantiates it on the first `get()`, not at boot —
so a command that never touches the database never opens it. The anti-pattern is opening the
connection inside `boot()` itself, or handing `registerService` an already-connected **object**:

```php
public function boot(): void
{
    // WIRING, not connecting: the class-string is resolved on first get(), not now.
    // Its constructor must NOT connect — it reads config and opens on first real query.
    $this->container->registerService(\App\Db\Connection::class, \App\Db\Connection::class);

    // ANTI-PATTERN — this opens the socket at boot, so `coa list` dies when the DB is down:
    // $this->container->registerService(\App\Db\Connection::class, Connection::fromConfig($cfg));
}
```

Make the connection object itself connect lazily (open on the first query, not in its constructor).
A plugin that genuinely needs a live connection before serving should open it in the request path,
never in `boot()`. The test that guards it is the cheapest one in the house: `coa list` must succeed
with the database down.

## Hooks

Every operation — from the terminal, the TUI, HTTP or MCP — runs through one seam that announces it:

```php
$dispatcher->subscribe('operation.executing', function (array $payload): void {
    $op = $payload['event']->operation;
    if ($op->mutating && $payload['event']->surface === 'http') {
        $payload['slot']->stop();                       // deny it
        // $payload['slot']->shortCircuit($cached);     // …or answer for it
    }
});

$dispatcher->subscribe('operation.executed', function (array $payload): void {
    $e = $payload['event'];   // ->result, ->surface, ->ran(), ->shortCircuited, ->stopped, ->error
});
```

`operation.executed` fires on **every** outcome — answered, served from a listener, stopped, thrown.
An audit trail with holes is worse than none: it teaches you to trust an incomplete list. And the
event carries the surface it came in through, because the same operation arriving over HTTP and on
the machine's own terminal does not always deserve the same answer.

## Running the suite

```bash
vendor/bin/phpunit
```

A fresh app runs the suite with its installed capabilities. For each optional exercise
the suite checks that a missing symbol belongs to a package absent from Composer.
With the package installed, the exercise must run. A broken installation fails.
Tests of the minimal house also run when the optional packages are present.

To require every positive exercise, install the optional packages listed in CI and run

```bash
MILPA_SUITE_COMPLETE=1 vendor/bin/phpunit --fail-on-skipped
```

## What is opt-in, and why

The box is deliberately small. Two examples of what it does **not** include:

- **Filesystem and shell primitives.** A framework that installs an agent with a shell by default is
  a security decision, not a packaging one. `read`/`write`/`edit`/`grep`/`shell` live in a separate
  plugin you install on purpose.
- **The remote plugin operations.** `plugins:list`, `:show`, `:enable` and `:disable` are here.
  `:install`, `:update` and `:remove` appear only once you wire a `PluginInstallerInterface` — an app
  that never reaches the network does not grow the operations that would.

## Layout

```
.milpa/foundation.json   the constitution — born EXPLICITLY unfounded (domain: null), filled by
                         the founding, amended only through recorded decisions
.milpa/decisions/        the choices that shaped this app: who, what, why
.milpa/evidence/         slice evidence — born empty, used from the founding itself
bin/coa                  the dispatcher — boots, projects, runs
bin/mcp-server.php       the same operations, over MCP (hands to `coa mcp`)
config/plugins.php       which plugins boot (a list you read in a diff)
config/operations.php    which packages contribute operations
config/http.php          which operations get an HTTP route (none by default), and the global middleware
config/boot.php          the container, the plugin list, and the identity chain
config/app.php           the config bag plugins read in boot()
public/index.php         the HTTP entry point
src/Http/IdentityChain.php  the principals index.php runs before the handler: Bearer, then passkey session
src/Http/NotFoundMiddleware.php the body of a 404 nobody wrote one for; one line of config/http.php turns it off
src/Http/IdentityWiring.php the registrations boot.php makes: the policy with milpa/auth, the Bearer with milpa/data
src/Plugins/HelloPlugin  the welcome page and its design asset routes (fonts and files)
src/Plugins/OperationsHttpPlugin  serves whatever config/http.php names
```

That is the whole of `src/`. The `agent` and `token:*` operations, the API-token store and its verifier,
and the conversation screen are not copied into your app: they ship in `milpa/app-runtime` and appear
when the capability they need is enabled (`coa capabilities` lists which).

`config/plugins.php` is a list, not a scan. What runs in this app is a versioned decision — a plugin
that installs itself from the network is an attack surface, not a convenience.

**Every Milpa is born with a constitution; not every Milpa needs a government yet.** The newborn's
only domain is *founding itself*: `.milpa/foundation.json` says what this app is — domain,
objective, boundaries, authorities — and it ships saying *not yet* (`domain: null`), with the
authorities already defaulting to the human: no app is born lawless, not even an unfounded one.
Declare the domain before scaffolding it; record the choices in `decisions/`; keep slice evidence
in `evidence/`. When the constitution needs to become verifiable, compiled law — ADRs with
supersession, enforced gates, corpus integrity — `milpa/governance` is one
`coa capabilities:enable governance` away, and it *adopts* the foundation as its antecedent, never
replaces it.

## Coming from an app you created before 0.21

Your app is not broken — it boots exactly as it did and every command still works. It is *frozen*:
26 of the 29 files in its `src/` were copied in the day you created it, and copied code never
receives an improvement again. From 0.21 those files ship as `milpa/app-runtime` instead.

**[UPGRADING.md](UPGRADING.md)** walks the migration: how to find out whether you edited any of them
first, then four steps and one check. Verified on a real 0.20.0 app — 29 operations before, the same
29 after.

## Coming from `milpa/skeleton`

`milpa/skeleton` was the previous `composer create-project` target and is now **abandoned** — this
package replaces it. Two entry points both saying *start here* is a second source of truth, and the
one a newcomer lands on decides what they believe Milpa is.

An app you already created from the skeleton keeps working: what it runs is your code, not that
package. If you are starting a new one, start here. What the skeleton brought and this does not are
`milpa/auth` and `milpa/data` — add them when your app needs them, which is the point of a floor you
build up from. Its one unique capability, the HTTP projection of operations, now lives in
`milpa/console` (with the auth-backed policy in `milpa/admin`).

## What this is NOT

It is not a web framework and it will not become one. There is no ORM, no template engine, no
router-with-batteries. `milpa/data` is here for one job — storing API tokens — and its four drivers
(file, sqlite, mysql, memory) are as much persistence as this floor takes a position on. `milpa/http` ships routing **contracts**; bring your own PSR-7 implementation
(this app ships `nyholm/psr7`) and your own persistence.

## Who this is not for

The list above says which features are missing. This one says which *architectures* are, because
choosing the operation as the atom is a choice about what the world is made of, and a reader
deserves to find that out here rather than three months in.

An `Operation` is a verb that answers once. That fits an app whose capabilities are things someone
— or something — decides to do, and it fits badly when the primitive is something else:

- **Event-sourced domains.** There is an event store in here, and the agent's own session state is
  built on it, but it is machinery rather than an offered primitive. If `OrderPlaced` is the thing
  your domain is made of, this floor gives you no natural home for it and you would be modelling
  events as verbs in the past tense.
- **Long-running workflows.** An operation is a step, not a sequence. A three-stage payment that
  survives restarts is not one operation and there is no orchestration primitive underneath it.
- **Streams and subscriptions.** An operation is called and returns. Continuous output — a feed, a
  tail, a live subscription — is not a shape it has.
- **Rich stateful UI.** Operations are stateless by design and the TUI projects them one at a time.
  An interface whose value is in its own accumulated state is not what a projector gives you.

And two limits that are current rather than architectural, stated so nobody discovers them by
surprise: a constitution is founded and amended by **one human authority** — the vocabulary is
`human`, there is no multi-signer deliberation — and there is **no demo mode**, so the agent will
tell you what it cannot reach instead of answering plausibly without having called anything. That
costs a first impression on purpose. An answer nobody produced teaches you to trust answers nobody
produced.

## Smaller than this: HTTP alone

If all you need is a few routes, you do not need this house. `milpa/http` answers requests by itself: eleven packages
and under 1 MB of files in `vendor/`. It has no kernel, no operations and nobody asking for consent.

```bash
composer require milpa/http nyholm/psr7 nyholm/psr7-server
```

`app.php` builds the application once and hands it over:

```php
<?php

declare(strict_types=1);

use Milpa\Http\JsonResponse;
use Milpa\Http\MicroApp;
use Milpa\Http\Routing\RouteResult;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestInterface;

require_once __DIR__ . '/vendor/autoload.php';

$factory = new Psr17Factory();
$app = new MicroApp($factory);
$app->get('/stock/{sku}', static fn (ServerRequestInterface $request, RouteResult $match) =>
    JsonResponse::of($factory, ['sku' => $match->parameter('sku')]));

return $app;
```

`public/index.php` reads one request and sends one answer:

```php
<?php

declare(strict_types=1);

use Milpa\Http\Server\IncomingRequestFactory;
use Nyholm\Psr7\Factory\Psr17Factory;

$app = require __DIR__ . '/../app.php';
$response = $app->handle(IncomingRequestFactory::creator(new Psr17Factory())->fromGlobals());

http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $value) {
        header("{$name}: {$value}", false);
    }
}
echo $response->getBody();
```

```bash
php -S 127.0.0.1:8080 -t public public/index.php
```

Any PSR-15 middleware is one line in `app.php`: with `middlewares/response-time` installed,
`$app->use(new Middlewares\ResponseTime());` puts `X-Response-Time` on every answer.

### Adding a capability, and taking it back

Each of these is a package you require and a file or two you write. `public/index.php` stays as it is, and what a
package stores is in a file of yours, outside `vendor/`.

| Require | Write | What it stores |
|---|---|---|
| `milpa/sql` | `PdoConnection::fromConfig(SqlConfig::sqliteFile(__DIR__ . '/var/app.sqlite'))` where you need the database | the SQLite file |
| `milpa/jobs` | `new FileJobStore(__DIR__ . '/var/queue.json')`, and a script with a `JobWorker` that your supervisor runs | the queue: pending jobs and dead letters |
| `milpa/mcp-server` | a script that hands each line of stdin to `new JsonRpcService($registry)`, over the tools you register | nothing |
| `milpa/roadrunner` and `spiral/roadrunner-http` | `bin/rr-worker.php`, which gives the same `app.php` to `RoadRunnerWorker::serve($worker, $app, $factory)`; it needs `ext-sockets` and the `rr` binary | nothing |

To take one back, delete the code that calls it and then `composer remove` it. Composer deletes nothing outside
`vendor/`, so the database and the queue stay where they are, and the package reads them again if you require it again.
Nobody runs the pending jobs meanwhile: if they cannot wait, let the worker empty the queue first.

In a house made with this package the same four are capabilities: `php bin/coa capabilities:enable milpa/sql --sign`
installs one and declares it. No command undoes that. Delete the line it added to `config/operations.php` (`milpa/sql`
and `milpa/jobs` add one, the other two do not) and `composer remove` the package.

## The box is small; the runtime is federated

This package is deliberately small, and that is only half the sentence. What you end up **running**
is this floor plus whichever of the sibling packages your app turns out to need — identity,
persistence, agent sessions, the model gateway, the MCP server, the dev tools. The framework stays
a floor; the capability layer accumulates outside it, on purpose, so that installing a plugin is
never the same act as publishing an API.

The consequence is that nobody should have to discover that federation one refusal at a time. Ask
the app instead:

```console
$ php bin/coa capabilities
```

It lists what is installed, what is available, and the exact command that grows into each one.

## One atom is offered. The rest are substrate

«Every capability is a declared `Operation`» is true, and read as a description of the whole system
it is misleading. The Operation is the atom **you** declare. Underneath it the runtime stands on four
more primitives, and none of them is something you write — which is a choice, not an omission, and it
belongs here rather than in the surprise three months from now.

| primitive | what it is | can you declare one? |
|---|---|---|
| **Operation** | a capability: name, schema, handler, and what it may do at worst | **yes — this is the extension point** |
| **Effect ceiling** | `mutation × externality × reversibility × authority`, plus what escalates it and how it rolls back | yes, as part of an Operation |
| **Gate** | what withholds a tool until a condition holds: an unnamed target, an unmet prerequisite, an unfounded app | **no — there is no public contract** |
| **Event** | the append-only stream the agent's session is rebuilt from | you can implement the store; it is not an app-level primitive |
| **Foundation** | the constitution and the decisions that amend it — one per app, written by its rite | no, but you **run** it: `foundation`, `foundation:found` |

The line between the first two rows and the last three is *who acts*. An Operation is something a
human or an agent decides to do, so it is offered, projected and gated. A Gate is something the
**system** does, and offering it as a capability would mean shipping an app whose agent can widen the
rules it runs under. That is the same reason `agent:answer` and `agent:mode` are filtered out of the
catalogue the agent itself receives: an authority that can rewrite its own limit is not an authority.

The honest consequence: **if you are looking for the list of things this runtime is made of, it is
five rows and not one.** If you are looking for the list of things you write, it is the first row.

## License

Apache-2.0 © Rodrigo Vicente - TeamX Agency

---

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=framework)**.
