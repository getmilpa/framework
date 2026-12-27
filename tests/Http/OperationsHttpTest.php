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

namespace App\Tests\Http;

use App\Tests\Support\OptIn;
use App\Plugins\OperationsHttpPlugin\OperationsHttpPlugin;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Operation;
use Milpa\Console\Http\HttpProjector;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Container\DIContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * La cuarta superficie de esta app: las operaciones que `config/http.php` nombre, servidas por HTTP.
 *
 * Lo que se cuida aquí no es que HTTP funcione —eso lo prueba `milpa/console`— sino las tres
 * decisiones de ESTA plantilla: que por default no se publique nada, que un nombre inventado se diga
 * al arrancar, y que una operación protegida no llegue a la red sin quién la proteja.
 */
final class OperationsHttpTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        // Un árbol de app de mentiras con la misma forma que ésta: `config/` con sus tres archivos.
        // El plugin lee su configuración de `dirname(__DIR__, 3)` respecto a SU archivo, así que la
        // prueba usa la subclase de abajo para apuntar a este árbol — la alternativa era escribir
        // dentro de `config/` del paquete real y confiar en borrarlo después.
        $this->tmp = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'milpa-fw-http-' . uniqid();
        mkdir($this->tmp . '/config', 0777, true);
        file_put_contents($this->tmp . '/config/plugins.php', "<?php\n\nreturn [\\Milpa\\Plugin\\Operations\\PluginManagementPlugin::class];\n");
        file_put_contents($this->tmp . '/config/operations.php', "<?php\n\nreturn [\\Milpa\\DevTools\\Operations\\DevToolsOperations::class];\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/config/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->tmp . '/config');
        @rmdir($this->tmp);
        parent::tearDown();
    }

    private function expose(string ...$nombres): void
    {
        file_put_contents(
            $this->tmp . '/config/http.php',
            "<?php\n\nreturn " . var_export(['expose' => array_values($nombres)], true) . ";\n",
        );
    }

    private function plugin(?OperationHttpPolicy $politica = null): OperationsHttpPlugin
    {
        $container = new DIContainer();
        $container->registerService(
            \Milpa\Plugin\Contracts\PluginRegistryInterface::class,
            new \Milpa\Plugin\Registry\InMemoryPluginRegistry(),
        );
        if ($politica !== null) {
            $container->registerService(OperationHttpPolicy::class, $politica);
        }

        // La raíz viaja por una propiedad estática y no por el constructor: `PluginInterface` fija la
        // firma a `($container)`, así que una subclase que agregue un argumento no es un plugin.
        $subclase = new #[\Milpa\Attributes\PluginMetadata(version: '0.1.0', author: 'milpa/framework', site: 'https://github.com/getmilpa/framework', name: 'IsolatedOperationsHttp', type: 'Web', )] class ($container) extends OperationsHttpPlugin {
            public static string $raiz = '';

            protected function appRoot(): string
            {
                return static::$raiz;
            }
        };
        $subclase::$raiz = $this->tmp;

        return $subclase;
    }

    /**
     * Por default NO se publica nada, ni siquiera lo que `coa` sí ofrece.
     *
     * Es la decisión de la plantilla: `coa` y MCP corren en la máquina de quien los invoca, y una ruta
     * HTTP la puede llamar cualquiera que alcance el servidor. Instalar un plugin no debería publicar
     * una API que nadie decidió.
     */
    public function testNothingIsPublishedUntilSomebodySaysSo(): void
    {
        $this->expose();

        self::assertSame([], $this->plugin()->routes());
    }

    /**
     * Lo nombrado sí se publica, con el verbo y la ruta que el átomo declara.
     *
     * Se usa `validate` y no una operación de plugins porque las de `milpa/plugin` declaran scopes:
     * en una app sin identidad, ninguna se puede publicar — y eso es la compuerta funcionando, no un
     * defecto de esta prueba.
     *
     * ── POR QUÉ ESTOS TRES CASOS SÍ SON FRONTERA (evidence/0103) ─────────────────────────────────
     *
     * decisions/0013 los listó como PISO, diciendo que «su fixture está mal, no la app». Se midió y
     * es al revés. El plugin arma su universo con `Operations::declared()` —sólo lo que declaran los
     * PLUGINS de la app, no lo que trae el runtime—, así que `capabilities` y las demás sin scopes
     * NO son candidatas. En un recién nacido quedan ocho, y las ocho declaran scopes.
     *
     * O sea: para medir «lo expuesto obtiene su ruta» hace falta una operación declarada por un
     * plugin y SIN scopes, y la única que existe la trae `milpa/devtools`. El autor original eligió
     * bien; lo que estaba mal era la clasificación.
     */
    public function testAnExposedOperationGetsItsRoute(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        $this->expose('validate');

        $rutas = $this->plugin()->routes();

        self::assertCount(1, $rutas);
        self::assertSame('/validate', $rutas[0]->path);
        self::assertSame('validate', $rutas[0]->name);
        self::assertSame([\Milpa\Http\HttpMethod::GET], $rutas[0]->methods);
    }

    /**
     * El comodín `*` publica TODAS las operaciones que declaran el surface http — la app optando por
     * todas sus ops http-capaces de una línea (greenhouse decisions/0194). Alcanza sólo las que ya
     * declararon http (el opt-in por-op sigue), y una política permisiva deja que las protegidas pasen
     * la compuerta de arranque; el runner sigue exigiendo el grant de cada una al atender.
     */
    public function testAWildcardExposesEveryHttpDeclaringOperation(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        $this->expose('*');

        $permisiva = new class () implements OperationHttpPolicy {
            public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
            {
                return null;
            }
        };

        $rutas = $this->plugin($permisiva)->routes();
        $paths = array_map(static fn (\Milpa\Http\Routing\Route $r): string => $r->path, $rutas);

        self::assertContains('/validate', $paths, 'the wildcard reaches an http-declaring operation');
    }

    /**
     * Un nombre que no corresponde a ninguna operación se dice AL ARRANCAR, con la lista de las que
     * hay.
     *
     * Ignorarlo dejaría a alguien esperando una ruta que nunca se registró, buscando el error en el
     * servidor web — lejos del archivo donde está el typo.
     */
    public function testAnUnknownOperationNameIsSaidAtBootWithTheOnesThatExist(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        $this->expose('validat');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/validat.*validate/s');

        $this->plugin()->routes();
    }

    /**
     * Una operación que exige identidad NO llega a la red sin quién la proteja: el arranque se
     * detiene.
     *
     * Es el caso REAL de esta plantilla y no un ejemplo de laboratorio: las siete operaciones de
     * `milpa/plugin` declaran scopes, así que una app sin identidad no puede publicar ninguna.
     *
     * `HttpProjector` ya se niega en tiempo de petición, y eso está bien como red. Pero aquí se puede
     * saber antes —la lista de expuestos se conoce al arrancar— así que el error le llega a quien
     * configuró en vez de a quien llamó.
     */
    /**
     * ── ESTE CASO ES EL PISO DE LA GUARDA, Y F2 LO CONFIRMÓ (evidence/0109) ──────────────────────
     *
     * El mecanismo tiene dos caminos que caen en lados opuestos de la compuerta de opt-ins:
     *
     *   «lo expuesto obtiene su ruta»  necesita una operación SIN scopes → sólo la traen las dev tools
     *   «sin política se RECHAZA»      necesita una CON scopes y ninguna política → un recién nacido
     *                                  tiene ocho y cero, así que lo mide de sobra
     *
     * evidence/0109 fue a construirle un piso a este mecanismo **y ya estaba aquí**. La mutación M5′
     * —destripar `assertGuarded()`— pone rojo el arm PELÓN, y esta prueba es una de las dos que la ven.
     *
     * Lo que sí quedó medido es que la M5 original de decisions/0013 —registrar la política bajo otra
     * llave— **apunta a código que no corre en una app pelona**: ese registro vive dentro de una guarda
     * de opt-ins. Su verde pelón no era el gate escondiendo piso; era una mutación mal apuntada.
     */
    public function testAProtectedOperationRefusesToBePublishedWithoutAPolicy(): void
    {
        // `plugins.enable` declara scopes `plugins:write`.
        $this->expose('plugins.enable');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/plugins\.enable/');

        $this->plugin()->routes();
    }

    /** Con política registrada, la misma operación sí se publica. */
    public function testWithAPolicyTheProtectedOperationIsPublished(): void
    {
        $this->expose('plugins.enable');

        $politica = new class () implements OperationHttpPolicy {
            public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
            {
                return null;
            }
        };

        $rutas = $this->plugin($politica)->routes();

        self::assertCount(1, $rutas);
        self::assertSame('plugins.enable', $rutas[0]->name);
        self::assertSame([\Milpa\Http\HttpMethod::POST], $rutas[0]->methods, 'muta, así que POST');
    }

    /**
     * A verb of a plugin is served without building the rest of the house, when the runtime knows how.
     *
     * Every request reads what `config/http.php` serves, so a provider of `config/operations.php` that nobody exposes
     * was built once per request. An older runtime has no way to narrow it, and answers the same operation.
     */
    public function testAVerbOfAPluginIsServedWithoutBuildingTheRestOfTheHouse(): void
    {
        $this->houseWithAProviderThatSaysWhenItIsBuilt();
        $this->expose('plugins.list');

        self::assertSame(['plugins.list'], $this->exposed());
        self::assertSame(!method_exists(Operations::class, 'declaredForNames'), BuiltProvider::$built);
    }

    /** Whatever a plugin does not answer is looked for in the whole house, and named by it when nobody does. */
    public function testWhateverAPluginDoesNotAnswerIsLookedForInTheWholeHouse(): void
    {
        $this->houseWithAProviderThatSaysWhenItIsBuilt();
        $this->expose('plugins.list', 'shelf.read');
        self::assertSame(['plugins.list', 'shelf.read'], $this->exposed());
        self::assertTrue(BuiltProvider::$built);

        $this->expose('*');
        self::assertContains('shelf.read', $this->exposed(), 'the wildcard asks for every one of them');

        $this->expose('plugins.list', 'nobody');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/«nobody».*plugins\.list.*shelf\.read/s');
        $this->exposed();
    }

    /** The wildcard asks for every operation of the house, so nothing is left unbuilt whatever the runtime knows. */
    public function testTheWildcardBuildsTheWholeHouseEvenBesideAName(): void
    {
        foreach ([['*'], ['plugins.list', '*']] as $names) {
            $this->houseWithAProviderThatSaysWhenItIsBuilt();
            $this->expose(...$names);

            self::assertContains('shelf.read', $this->exposed());
            self::assertTrue(BuiltProvider::$built, implode(' and ', $names));
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function housesAskedForTheirRoutes(): iterable
    {
        yield 'nothing exposed' => ["['expose' => []]", 0];
        yield 'one operation' => ["['expose' => ['shelf.read']]", 1];
        yield 'the document turned off' => ["['expose' => ['shelf.read'], 'openapi' => false]", 1];
    }

    /** `config/http.php` runs once for all the routes, so what is exposed and what is documented cannot be two answers. */
    #[DataProvider('housesAskedForTheirRoutes')]
    public function testTheRoutesReadTheDeclarationOnce(string $declared, int $routes): void
    {
        $this->houseWithAProviderThatSaysWhenItIsBuilt();
        $this->declareCountingReads($declared);
        $plugin = $this->plugin();

        self::assertCount($routes, $plugin->routes());
        self::assertSame(1, $this->reads());

        $plugin->routes();
        self::assertSame(2, $this->reads(), 'a worker that asks again reads what the file says now');

        self::assertCount($routes, $plugin->exposedOperations());
        self::assertSame(3, $this->reads(), 'and so does whoever asks only what is exposed');
    }

    /** A document that cannot be mounted still stops the boot, and is found in the same reading. */
    public function testADocumentThatCannotBeMountedIsRefusedInTheSameReading(): void
    {
        $this->houseWithAProviderThatSaysWhenItIsBuilt();
        $this->declareCountingReads("['expose' => ['shelf.read'], 'openapi' => '']");
        try {
            $this->plugin()->routes();
            self::fail('An empty path is not a place to mount a document.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("'openapi'", $error->getMessage());
        }
        self::assertSame(1, $this->reads());
    }

    /** Neither a house without the file nor one whose file returns nothing publishes anything. */
    public function testAHouseThatDeclaresNothingHasNoRoutes(): void
    {
        self::assertSame([], $this->plugin()->routes());
        self::assertSame([], $this->plugin()->exposedOperations());

        file_put_contents($this->tmp . '/config/http.php', "<?php\n");
        self::assertSame([], $this->plugin()->routes());
        self::assertSame([], $this->plugin()->exposedOperations());
    }

    private function declareCountingReads(string $declared): void
    {
        file_put_contents($this->tmp . '/config/http.php', "<?php\n\nfile_put_contents(__DIR__ . '/reads', '.', FILE_APPEND);\n\nreturn {$declared};\n");
    }

    private function reads(): int
    {
        return \strlen((string) file_get_contents($this->tmp . '/config/reads'));
    }

    private function houseWithAProviderThatSaysWhenItIsBuilt(): void
    {
        BuiltProvider::$built = false;
        file_put_contents($this->tmp . '/config/operations.php', "<?php\n\nreturn [\\" . BuiltProvider::class . "::class];\n");
    }

    /** @return list<string> */
    private function exposed(): array
    {
        return array_map(static fn (Operation $operation): string => $operation->name, $this->plugin()->exposedOperations());
    }

    /**
     * El proyector queda registrado bajo su clase — sin eso las rutas contestarían 404.
     *
     * Cada ruta apunta a `HandlerReference(HttpProjector::class, 'handle')` y se resuelve por esa
     * llave al despachar: publicar rutas sin registrar la instancia es publicar 404s.
     */
    public function testTheProjectorIsRegisteredSoTheRoutesCanResolve(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        $this->expose('validate');

        $plugin = $this->plugin();
        $plugin->routes();

        self::assertTrue($plugin->container()->has(HttpProjector::class));
    }

    public function testOpenApiRouteStaysOffByDefaultAndRefusesInvalidOrUninstalledSetupFailClosed(): void
    {
        file_put_contents(
            $this->tmp . '/config/http.php',
            "<?php\n\nreturn ['expose' => [], 'openapi' => false];\n",
        );
        self::assertSame([], $this->plugin()->routes());

        file_put_contents(
            $this->tmp . '/config/http.php',
            "<?php\n\nreturn ['expose' => [], 'openapi' => 123];\n",
        );
        try {
            $this->plugin()->routes();
            self::fail('Expected RuntimeException for non-string openapi path.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('openapi', $error->getMessage());
        }

        file_put_contents(
            $this->tmp . '/config/http.php',
            "<?php\n\nreturn ['expose' => [], 'openapi' => '/openapi.json'];\n",
        );
        if (!class_exists('Milpa\\OpenApi\\Http\\OpenApiController')) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/milpa\/openapi/');
            $this->plugin()->routes();

            return;
        }

        // When milpa/openapi >=0.3 is installed, missing OpenApiSourceInterface fails closed,
        // and registering a source mounts GET /openapi.json serving valid OpenAPI 3.1 JSON.
        try {
            $this->plugin()->routes();
            self::fail('Expected RuntimeException when OpenApiSourceInterface is not registered.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('OpenApiSourceInterface', $error->getMessage());
        }

        $plugin = $this->plugin();
        $plugin->container()->registerService(
            \Milpa\OpenApi\OpenApiSourceInterface::class,
            new class () implements \Milpa\OpenApi\OpenApiSourceInterface {
                public function info(): \Milpa\OpenApi\OpenApiInfo
                {
                    return new \Milpa\OpenApi\OpenApiInfo('Test App', '1.0.0');
                }

                public function operations(): array
                {
                    return [];
                }

                public function routes(): array
                {
                    return [];
                }
            },
        );
        $routes = $plugin->routes();
        self::assertCount(1, $routes);
        self::assertSame('/openapi.json', $routes[0]->path);
        self::assertSame('openapi.spec', $routes[0]->name);
        self::assertTrue($plugin->container()->has(\Milpa\OpenApi\Http\OpenApiController::class));

        /** @var \Milpa\OpenApi\Http\OpenApiController $controller */
        $controller = $plugin->container()->get(\Milpa\OpenApi\Http\OpenApiController::class);
        $response = $controller->show((new \Nyholm\Psr7\Factory\Psr17Factory())->createServerRequest('GET', '/openapi.json'));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('3.1.0', $decoded['openapi'] ?? null);
        self::assertSame('Test App', $decoded['info']['title'] ?? null);

        // Invalid literal path in config/http.php also fails closed at boot.
        file_put_contents(
            $this->tmp . '/config/http.php',
            "<?php\n\nreturn ['expose' => [], 'openapi' => '/openapi/{version}'];\n",
        );
        try {
            $plugin->routes();
            self::fail('Expected RuntimeException for parameterized openapi path.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("config/http.php 'openapi'", $error->getMessage());
        }
    }
}
