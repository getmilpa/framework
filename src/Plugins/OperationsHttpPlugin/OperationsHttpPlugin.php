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

namespace App\Plugins\OperationsHttpPlugin;

use Milpa\AppRuntime\Support\Operations;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\Operation;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Console\FileConfirmTokenStore;
use Milpa\Console\Http\HttpProjector;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Console\Consent;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;

/**
 * Sirve por HTTP las operaciones que `config/http.php` nombra — y NADA más.
 *
 * La cuarta superficie. `coa` y MCP ya proyectan todos los átomos de esta app; esto proyecta los que
 * decidas publicar, con la misma ruta que `$op->path` declara o una derivada de su nombre.
 *
 * ── POR QUÉ NO EXPONE TODO ──────────────────────────────────────────────────────────────────────
 *
 * Porque `coa` y MCP corren en la máquina de quien los invoca, y una ruta HTTP la puede llamar
 * cualquiera que alcance el servidor. Exponer todo por default convertiría instalar un plugin en
 * publicar una API sin que nadie lo hubiera decidido. La lista vacía de `config/http.php` es el
 * default, y prender algo cuesta una línea que se lee en un diff.
 *
 * ── EL ARRANQUE SE DETIENE SI FALTA LA POLÍTICA ─────────────────────────────────────────────────
 *
 * Un átomo que declara `scopes` o `permission` necesita quién decida si quien llama puede.
 * {@see HttpProjector} se niega en tiempo de PETICIÓN cuando no hay política —con un 500— y eso está
 * bien como red, pero aquí se puede saber antes: la lista de expuestos es conocida al arrancar. Así
 * que se comprueba al arrancar, que es cuando quien configuró está mirando, en vez de a la mitad de
 * una petición de alguien más.
 */
#[PluginMetadata(
    version: '0.1.0',
    author: 'milpa/framework', // the skeleton's own — make it yours when you make the plugin yours
    site: 'https://github.com/getmilpa/framework',
    name: 'OperationsHttp',
    type: 'Web',
)]
class OperationsHttpPlugin implements PluginInterface, RouteProviderInterface
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /**
     * La raíz de esta app.
     *
     * Es un método y no una constante para que una prueba pueda apuntar a un árbol propio: la
     * alternativa era escribir dentro del `config/` real y confiar en borrarlo después.
     */
    protected function appRoot(): string
    {
        return \dirname(__DIR__, 3);
    }

    /** El contenedor con el que se armó — donde queda registrado el proyector. */
    public function container(): DIContainerInterface
    {
        return $this->container;
    }

    public function boot(): void
    {
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }

    /**
     * Una ruta por operación expuesta, todas atendidas por el mismo proyector.
     *
     * El proyector se registra en el contenedor bajo su propia clase porque cada ruta apunta a
     * `HandlerReference(HttpProjector::class, 'handle')` y se resuelve por esa llave al despachar.
     * Tiene que haber UNA instancia: dos plugins registrando la suya harían que las rutas de la
     * primera resolvieran a una instancia que no conoce su operación, y contestaran 404.
     *
     * @return list<\Milpa\Http\Routing\Route>
     */
    public function routes(): array
    {
        $routes = [];
        $config = $this->httpConfig();
        $expuestas = $this->exposed($config);
        if ($expuestas !== []) {
            $politica = $this->container->has(OperationHttpPolicy::class)
                ? $this->container->get(OperationHttpPolicy::class)
                : null;

            $this->assertGuarded($expuestas, $politica instanceof OperationHttpPolicy);

            $psr17 = new Psr17Factory();
            // Thread the event dispatcher when the app wired one, so an operation executed over HTTP
            // emits operation.executed WITH its invocation context (actor/executor/authority) — the
            // attribution the direct path lacked (greenhouse evidence/0362). A tiny app that wires none
            // gets null and runs exactly as before.
            $eventos = $this->container->has(MilpaEventDispatcherInterface::class)
                ? $this->container->get(MilpaEventDispatcherInterface::class)
                : null;
            $logger = $this->container->has(LoggerInterface::class)
                ? $this->container->get(LoggerInterface::class)
                : null;
            $proyector = new HttpProjector(
                $expuestas,
                $this->container,
                $psr17,
                $psr17,
                tokens: new FileConfirmTokenStore($this->appRoot() . '/storage/confirm-tokens.json'),
                policy: $politica instanceof OperationHttpPolicy ? $politica : null,
                dispatcher: $eventos instanceof MilpaEventDispatcherInterface ? $eventos : null,
                logger: $logger instanceof LoggerInterface ? $logger : null,
            );

            $this->container->registerService(HttpProjector::class, $proyector);
            $routes = $proyector->routes();
        }

        $openApiRoute = $this->openApiRoute($config);
        if ($openApiRoute !== null) {
            $routes[] = $openApiRoute;
        }

        return $routes;
    }

    /**
     * Mounts the opt-in OpenAPI 3.1 HTTP route when `config/http.php` declares `'openapi' => '/path'`.
     * Fails closed at boot if `milpa/openapi` (>=0.3) or `OpenApiSourceInterface` is missing, or if
     * the declared path is not a valid literal GET path.
     *
     * @param array{expose?: list<string>, openapi?: mixed} $config
     */
    private function openApiRoute(array $config): ?\Milpa\Http\Routing\Route
    {
        $raw = $config['openapi'] ?? false;
        if ($raw === false) {
            return null;
        }
        if (!\is_string($raw) || trim($raw) === '') {
            throw new \RuntimeException("config/http.php 'openapi' debe ser false o una ruta GET literal (p. ej. '/openapi.json').");
        }

        $controllerClass = 'Milpa\\OpenApi\\Http\\OpenApiController';
        $sourceInterface = 'Milpa\\OpenApi\\OpenApiSourceInterface';
        if (!class_exists($controllerClass) || !interface_exists($sourceInterface)) {
            throw new \RuntimeException(
                "config/http.php monta OpenAPI en «{$raw}», pero milpa/openapi (>=0.3.0) no está instalado. "
                . 'Habilita la capacidad con `php bin/coa capabilities:enable milpa/openapi --sign` o pon `openapi => false`.',
            );
        }

        if (!$this->container->has($sourceInterface)) {
            throw new \RuntimeException(
                "config/http.php monta OpenAPI en «{$raw}», pero el contenedor no registra {$sourceInterface}.",
            );
        }

        $source = $this->container->get($sourceInterface);
        if (!\is_object($source) || !is_a($source, $sourceInterface)) {
            throw new \RuntimeException("El servicio {$sourceInterface} debe implementar {$sourceInterface}.");
        }

        try {
            /** @var \Milpa\Http\Routing\Route $route */
            $route = $controllerClass::route($raw);
        } catch (\InvalidArgumentException $error) {
            throw new \RuntimeException("config/http.php 'openapi': " . $error->getMessage(), 0, $error);
        }

        if (!$this->container->has($controllerClass)) {
            $this->container->registerService(
                $controllerClass,
                new $controllerClass($source, new Psr17Factory()),
            );
        }

        return $route;
    }

    /**
     * Returns the operations explicitly exposed by `config/http.php` so opt-in capabilities such as
     * `milpa/openapi` can inspect the live HTTP operation surface without re-parsing config files
     * (greenhouse decisions/0650).
     *
     * @return list<Operation>
     */
    public function exposedOperations(): array
    {
        return $this->exposed($this->httpConfig());
    }

    /**
     * What `config/http.php` declares, or nothing when the file is missing or returns something else.
     *
     * {@see self::routes()} reads it once and hands it over, so every route of a request comes from the same reading.
     * Nothing is kept: a worker that asks again gets what the file says then.
     *
     * @return array{expose?: list<string>, openapi?: mixed}
     */
    private function httpConfig(): array
    {
        $file = $this->appRoot() . '/config/http.php';
        $declared = is_file($file) ? require $file : [];

        return \is_array($declared) ? $declared : [];
    }

    /**
     * Los átomos que `config/http.php` nombra, entre todos los que esta app declara.
     *
     * Un nombre que no corresponde a ninguna operación se DICE al arrancar. Ignorarlo dejaría a
     * alguien esperando una ruta que nunca se registró, y buscando el error en el servidor web.
     *
     * @param array{expose?: list<string>, openapi?: mixed} $config
     *
     * @return list<Operation>
     */
    private function exposed(array $config): array
    {
        $nombres = $config['expose'] ?? [];
        if ($nombres === []) {
            return [];
        }
        $root = $this->appRoot();

        /** @var list<class-string> $declarados */
        $declarados = require $root . '/config/plugins.php';

        $porNombre = [];
        foreach ($this->offered(Operations::class, $declarados, $root, $nombres) as $operacion) {
            $porNombre[$operacion->name] = $operacion;
        }

        // A wildcard exposes every operation that DECLARED the http surface — the app opting in to all its
        // http-capable atoms at once (greenhouse decisions/0194). It reaches only ops whose author already
        // added 'http' to their surfaces (the per-op opt-in still holds), the runner still enforces each
        // op's grant, and assertGuarded() below still refuses to publish a scoped/permissioned op without a
        // policy. It is one line in a diff, read the same as any other expose — an explicit app choice.
        if (in_array('*', $nombres, true)) {
            return array_values(array_filter(
                $porNombre,
                static fn (Operation $operacion): bool => $operacion->supportsSurface('http'),
            ));
        }

        $expuestas = [];
        foreach ($nombres as $nombre) {
            if (!isset($porNombre[$nombre])) {
                throw new \RuntimeException(
                    "config/http.php expone «{$nombre}» y ninguna operación se llama así. "
                    . 'Las que hay: ' . implode(', ', array_keys($porNombre)) . '.',
                );
            }
            $expuestas[] = $porNombre[$nombre];
        }

        return $expuestas;
    }

    /**
     * The operations to look the exposed names up in: what the app wrote when that answers every name, else all.
     *
     * Every request reads this, and building the providers of the whole house to serve one verb of the app is most
     * of what it cost. The runtime decides when the app's own are enough. One that cannot narrow, before
     * `Operations::declaredForNames()`, reads the whole house as it always did; so does `*`, which asks for all.
     *
     * @param class-string       $runtime    who reads the declarations, passed so that both kinds are looked at
     * @param list<class-string> $declarados
     * @param list<string>       $nombres
     *
     * @return iterable<Operation>
     */
    private function offered(string $runtime, array $declarados, string $root, array $nombres): iterable
    {
        return !in_array('*', $nombres, true) && method_exists($runtime, 'declaredForNames')
            ? $runtime::declaredForNames($this->container, $declarados, $root, $nombres)
            : Operations::declared($this->container, $declarados, $root);
    }

    /**
     * Ninguna operación protegida se publica sin quién la proteja.
     *
     * Se comprueba al ARRANCAR y no al atender: la lista de expuestos ya se conoce, así que el error
     * puede llegarle a quien configuró en vez de a quien llamó.
     *
     * 🚨 SE LE PREGUNTA A {@see Consent}, NO SE RE-DERIVA. Y las dos versiones anteriores de esta
     * comprobación son la lección.
     *
     * Leía `scopes` y `permission`, y `provider:declare` no declaraba ninguna: exigía FIRMA, que es lo
     * que lee el CLI. Pasó de largo, y su superficie HTTP convirtió «necesita tu firma» en «necesita un
     * token que yo mismo te doy» — dos POST del mismo origen escribieron una credencial
     * (greenhouse decisions/0274, decisions/0275).
     *
     * Entonces agregué `requiresConfirmation`. Y `config:set` **siguió pasando**, porque su
     * consentimiento no se DECLARA: se DERIVA de su techo por la regla S2 (`decisions/0019`,
     * `decisions/0028`). Medido en ganado: dos POST del mismo origen, sin sesión, cambiaron
     * `agent.baseUrl` — **a dónde habla el agente** —, así que todo el contexto que manda se iría al
     * servidor de quien lo hiciera. Peor que la credencial (`decisions/0278`).
     *
     * **Una guarda que re-deriva una decisión de la que otro componente es dueño se le va a separar.**
     * `Consent::demanded()` es esa autoridad — la misma que el CLI consulta para pedir `--sign` — y lee
     * `requiresConfirmation` PRIMERO y la regla S2 después. Preguntarle en vez de reconstruirla es lo
     * que hace que esta guarda y el CLI no puedan discrepar.
     *
     * **Una compuerta que está bien en una superficie y ausente en la otra está a la altura de la más
     * baja.** Si el CLI pide una firma, un anfitrión HTTP tiene que tener a alguien que juzgue quién
     * llama.
     *
     * Y ESTA GUARDA NO PUEDE VER SI UN HANDLER SE NIEGA SOLO. `session:own` no necesita política —su
     * handler lee la autorización concedida y se niega sin ella, porque ahí la firma es el payload y no
     * una compuerta— pero eso vive en el CUERPO, no en la declaración. Así que se refusa sobre lo que
     * se declara, y el costo para un anfitrión que quiera exponer una así es una línea de config, no
     * una sorpresa en producción. Medido sobre una app real con admin y agent-workspace: el ensanche
     * atrapa CERO operaciones hoy — cuesta nada y caza la próxima.
     *
     * @param list<Operation> $expuestas
     */
    private function assertGuarded(array $expuestas, bool $hayPolitica): void
    {
        // 🚨 LO INJUZGABLE SE REFUSA AUNQUE HAYA POLÍTICA, y esa es la corrección más grande.
        //
        // Una política sólo puede exigir lo que la operación DECLARA. Una que pide consentimiento y no
        // declara scope ni permiso no le da nada que juzgar — así que tener política no la protege.
        // Medido en ganado CON política registrada: dos POST del mismo origen, sin sesión, cambiaron
        // `agent.baseUrl` (greenhouse decisions/0278).
        $injuzgables = [];
        foreach ($expuestas as $operacion) {
            if ($operacion->scopes === [] && $operacion->permission === null && Consent::demanded($operacion)) {
                $injuzgables[] = $operacion->name;
            }
        }
        if ($injuzgables !== []) {
            throw new \RuntimeException(
                'config/http.php expone operaciones que exigen consentimiento y no declaran scope ni permiso ('
                . implode(', ', $injuzgables) . '): ninguna ' . OperationHttpPolicy::class . ' puede juzgarlas, '
                . 'porque una política sólo exige lo que la operación declara. Declárales un scope o quítalas de la lista.',
            );
        }

        if ($hayPolitica) {
            return;
        }

        $protegidas = [];
        foreach ($expuestas as $operacion) {
            // Los scopes y el permiso siguen contando por sí solos: una operación con scope necesita
            // política aunque no pida consentimiento. Y el consentimiento se PREGUNTA, con argumentos
            // vacíos, que es la pregunta correcta al arrancar: «¿esta operación pide consentimiento?»,
            // no «¿lo pide para estos argumentos?».
            if ($operacion->scopes !== [] || $operacion->permission !== null || Consent::demanded($operacion)) {
                $protegidas[] = $operacion->name;
            }
        }

        if ($protegidas !== []) {
            throw new \RuntimeException(
                'config/http.php expone operaciones que exigen identidad o consentimiento ('
                . implode(', ', $protegidas) . ') '
                . 'y esta app no registró un ' . OperationHttpPolicy::class . '. '
                . 'Registra uno —milpa/auth publica AuthOperationHttpPolicy— o quita esas de la lista.',
            );
        }
    }
}
