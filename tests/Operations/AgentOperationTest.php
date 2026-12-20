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

namespace App\Tests\Operations;

use App\Tests\Support\OptIn;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Agent\AutonomyMode;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionStore;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * El agente de esta app, y sobre todo lo que hace cuando NO puede correr.
 *
 * `milpa/ai-gateway` venía instalado con el framework desde la 0.1.0 y nadie lo llamaba: estaba en el
 * árbol de dependencias y no existía para quien creaba una app. Lo que se prueba aquí es la línea que
 * faltaba y, más importante, que sin llave diga qué falta en vez de contestar algo plausible — un
 * agente que responde sin haber preguntado a nadie es peor que uno que no arranca.
 */
final class AgentOperationTest extends TestCase
{
    /** The gateway offers the operation. The agent and event store hold its session. */
    private const RUN = ['Milpa\Agent\AutonomyMode', 'Milpa\Agent\SessionStore', 'Milpa\EventStore\InMemoryEventStore', 'Milpa\AiGateway\OptionTable'];

    /** Plan projection needs the board contract even when there is no model call. */
    private const PLAN = ['Milpa\Agent\AutonomyMode', 'Milpa\Agent\SessionStore', 'Milpa\EventStore\InMemoryEventStore', 'Milpa\AiGateway\PlanBoard'];

    /** @var array<string, string|false> */
    private array $entornoPrevio = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Sin esto, una máquina con la llave exportada saldría a la red desde una prueba unitaria —
        // y pasaría o fallaría según quién la corra.
        foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY'] as $var) {
            $this->entornoPrevio[$var] = getenv($var);
            putenv($var);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->entornoPrevio as $var => $valor) {
            if (\is_string($valor)) {
                putenv("{$var}={$valor}");
            }
        }
        parent::tearDown();
    }

    private function operacion(): Operation
    {
        return $this->operacionDe(new AgentOperations(new DIContainer()));
    }

    /**
     * `agent`, ASKED FOR BY NAME — y antes se pedía por posición.
     *
     * El grupo tenía una sola operación, así que `[0]` era `agent` por accidente de aritmética.
     * Desde `app-runtime` 0.11 también aporta `agent:catalogue`, que NO está detrás de la misma
     * guarda a propósito: fundir dos capacidades en una guarda hace que la instalada conteste por
     * la que falta.
     *
     * Un índice posicional dentro de un grupo que crece no falla: **devuelve la operación
     * equivocada y sigue verde**. Sin `milpa/agent` este ayudante ya estaba entregando
     * `agent:catalogue` a pruebas escritas sobre `agent`, y lo único que lo tapaba era que esos
     * casos saltan sin el paquete. Pedir por nombre convierte el crecimiento del grupo en un
     * fallo que dice cuál falta, en vez de en una prueba que mide otra cosa.
     *
     * ── Y EL OPT-IN VIVE AQUÍ, NO EN CADA CASO ──────────────────────────────────────────────────
     *
     * `agent` sólo se declara cuando la capacidad `agent-runs` está instalada, y quien la provee es
     * `milpa/ai-gateway` — no `milpa/agent`, que es la que el nombre sugiere. Cinco casos de este
     * archivo pedían opt-in por las sesiones y el almacén de eventos y **no por la compuerta que de
     * verdad hace existir la operación**, así que en una instalación con el agente y sin el gateway
     * corrían y fallaban.
     *
     * Se declara en el ayudante porque **el requisito es del valor que devuelve**, no del caso que
     * lo pide: puesto en cada caso, el sexto que se escriba lo va a olvidar igual que lo olvidaron
     * estos cinco.
     */
    private function operacionDe(AgentOperations $proveedor): Operation
    {
        OptIn::needs('Milpa\AiGateway\OptionTable');

        foreach ($proveedor->operations() as $operacion) {
            if ($operacion->name === 'agent') {
                return $operacion;
            }
        }

        self::fail('el grupo del agente ya no ofrece la operación «agent»');
    }

    /** Keep the real tool registry while each agent gets its own ledger and service bindings. */
    private function agentContainer(): DIContainer
    {
        if (!class_exists(InMemoryEventStore::class) || !class_exists(SessionStore::class) || !interface_exists(EventStoreInterface::class)) {
            self::fail('A run needs the session store and its event sink.');
        }
        $events = new InMemoryEventStore();
        $container = new DIContainer();
        $container->registerService(Kernel::class, \App\Tests\Support\OperationsTest::bootedKernel());
        $container->registerService(EventStoreInterface::class, $events);
        $container->registerService(SessionStore::class, new SessionStore($events));

        return $container;
    }

    /**
     * Un agente con llave, con herramientas, y sin red: la única parte que sale a internet está
     * sustituida.
     *
     * @param \Closure(string): string $responder
     */
    private function agenteQueContesta(\Closure $responder): AgentOperations
    {
        putenv('ANTHROPIC_API_KEY=llave-de-prueba');

        return new ScriptedAgent($this->agentContainer(), $responder, steps: 2);
    }

    /**
     * Con llave y con herramientas, la respuesta del agente ES el resultado — y viene con cuántos
     * pasos dio y cuántas herramientas tenía.
     *
     * Los dos números no son adorno: sin ellos, «el agente contestó» no distingue entre haber usado
     * las herramientas de esta app y haber contestado de memoria.
     */
    public function testTheAnswerComesBackWithTheStepsItTookAndTheToolsItHad(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $agente = $this->agenteQueContesta(static fn (string $p): string => "contesté a: {$p}");
        $r = $this->llamar($agente, ['prompt' => 'lista los plugins']);

        self::assertTrue($r['ok']);
        self::assertSame('contesté a: lista los plugins', $r['answer']);
        self::assertSame(2, $r['steps']);
        self::assertGreaterThan(0, $r['tools'], 'un agente sin herramientas no puede hacer nada con esta app');
    }

    /**
     * Si el proveedor truena, el motivo llega TAL CUAL.
     *
     * Viene del otro lado —una llave inválida, un modelo que no existe, la red— y quien lo lee
     * necesita esa frase para saber qué arreglar; reformularla la empeora.
     */
    public function testAProviderFailureComesBackVerbatim(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $agente = $this->agenteQueContesta(static function (string $p): string {
            throw new \RuntimeException('Anthropic API Error: HTTP 401 Unauthorized');
        });
        $r = $this->llamar($agente, ['prompt' => 'lo que sea']);

        self::assertFalse($r['ok']);
        self::assertSame('Anthropic API Error: HTTP 401 Unauthorized', $r['error']);
    }

    /**
     * Con OPENAI_API_KEY y sin la de Anthropic, el proveedor que se usa es OpenAI — y el modelo sale
     * de `config/app.php` si lo declara.
     *
     * Importa porque la llave y el modelo tienen que viajar juntos: una llave de OpenAI con el modelo
     * default de Anthropic falla del otro lado, con un mensaje que no dice que la culpa fue de aquí.
     */
    public function testTheProviderFollowsWhichKeyIsPresent(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        putenv('OPENAI_API_KEY=llave-openai');

        // La captura va por propiedad ESTÁTICA: una readonly no se puede escribir después de
        // construirse, y una referencia a un array local tampoco (`Cannot indirectly modify`).
        $agente = new ScriptedAgent($this->agentContainer(), static fn (string $prompt): string => 'ok');
        $this->llamar($agente, ['prompt' => 'algo']);

        self::assertSame('openai', $agente->provider);
        self::assertSame('llave-openai', $agente->key);
        self::assertSame('gpt-4o', $agente->model, 'sin `agent.model` declarado, el default del proveedor');
    }

    /**
     * Sin kernel en el contenedor no hay catálogo de herramientas, y se dice.
     *
     * Es el caso de una app que llama a esta operación fuera de su terminal: sin herramientas, un
     * agente no puede hacer nada con la app, y contestar «no tengo herramientas» es más útil que
     * contestar de memoria.
     */
    public function testWithoutAKernelThereAreNoToolsAndItSaysSo(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        putenv('ANTHROPIC_API_KEY=llave-de-prueba');

        $r = $this->llamar(new AgentOperations(new DIContainer()), ['prompt' => 'algo']);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('exposed no operation as a tool', (string) $r['error']);
    }

    /**
     * Sin llave configurada dice QUÉ falta y CÓMO ponerla, y no inventa una respuesta.
     *
     * Es la mitad que importa de esta operación: un modo demo que contesta algo verosímil sin haber
     * llamado a ningún modelo enseña a confiar en respuestas que nadie produjo.
     */
    public function testWithoutAKeyItSaysWhatIsMissingInsteadOfPretending(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $r = $this->llamar(new AgentOperations(new DIContainer()), ['prompt' => 'lista los plugins']);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('API key', (string) $r['error']);
        self::assertStringContainsString('ANTHROPIC_API_KEY', (string) $r['hint']);
        self::assertArrayNotHasKey('answer', $r, 'sin llave no hay respuesta que dar');
    }

    /** Sin prompt no se le pregunta nada a nadie. */
    public function testWithoutAPromptItRefusesBeforeReachingAnybody(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $r = $this->llamar(new AgentOperations(new DIContainer()), []);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('prompt', (string) $r['error']);
    }

    /**
     * MUTA y NO pide firma, a propósito.
     *
     * El agente puede llamar operaciones que cambian cosas, así que decir que no muta sería mentir.
     * Pero la firma la pide cada herramienta que la exige, cuando la exige: una firma aquí
     * consentiría «lo que el agente decida», que es exactamente lo que no se puede consentir de
     * antemano.
     */
    public function testItMutatesAndLeavesTheSignatureToEachToolThatDemandsIt(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $op = $this->operacion();

        self::assertTrue($op->mutating);
        self::assertFalse($op->requiresConfirmation);
    }

    /**
     * En la terminal y por HTTP — no por MCP.
     *
     * Correr al agente por HTTP con las credenciales del servidor era «otra decisión»; desde
     * greenhouse decisions/0190 el canal web LA tomó: un turno gobernado por la superficie http es lo
     * que el Desktop maneja, con su consentimiento y atribución. Sigue fuera de MCP —un agente que se
     * ofrece a otro agente es un bucle que nadie pidió.
     */
    public function testItRunsInTheTerminalAndOverHttpButNotMcp(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $op = $this->operacion();

        self::assertTrue($op->supportsSurface('cli'));
        self::assertTrue($op->supportsSurface('http'), 'el turno gobernado por http lo maneja el Desktop (greenhouse decisions/0190)');
        self::assertFalse($op->supportsSurface('mcp'), 'un agente que se ofrece a otro agente es un bucle que nadie pidió');
    }

    /**
     * Un endpoint declarado GANA sobre cualquier llave de proveedor que ande en el entorno.
     *
     * Quien apuntó su agente a un modelo local no quiere que una `ANTHROPIC_API_KEY` olvidada lo mande
     * a otro lado — y a cobrar. Se comprueba por lo que llega a `ask()`, que es lo que decide a dónde
     * sale la petición.
     */
    public function testADeclaredEndpointWinsOverAProviderKeyInTheEnvironment(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        putenv('ANTHROPIC_API_KEY=una-llave-olvidada');
        putenv('MILPA_AGENT_BASE_URL=https://model.example');
        putenv('MILPA_AGENT_MODEL=qwen3-coder:30b');
        putenv('MILPA_AGENT_API_KEY=local');

        try {
            $agente = new ScriptedAgent($this->agentContainer(), static fn (string $prompt): string => 'ok');
            $this->llamar($agente, ['prompt' => 'algo']);

            self::assertSame('openai', $agente->provider, 'un endpoint local habla el dialecto de OpenAI');
            self::assertSame('local', $agente->key, 'la llave del proveedor público no se usa');
            self::assertSame('qwen3-coder:30b', $agente->model);
        } finally {
            putenv('MILPA_AGENT_BASE_URL');
            putenv('MILPA_AGENT_MODEL');
            putenv('MILPA_AGENT_API_KEY');
        }
    }

    /**
     * La auth básica del endpoint viaja como encabezado, no como llave.
     *
     * Un endpoint local detrás de auth básica no acepta el Bearer del proveedor, y sin esto la única
     * salida era no usarlo.
     */
    public function testBasicAuthBecomesAnAuthorizationHeader(): void
    {
        putenv('MILPA_AGENT_BASIC_AUTH=example-user:example-password');

        try {
            $agente = new AgentOperations(new DIContainer());
            $metodo = new \ReflectionMethod($agente, 'extraHeaders');
            /** @var array<string, string> $headers */
            $headers = $metodo->invoke($agente);

            self::assertSame('Basic ' . base64_encode('example-user:example-password'), $headers['Authorization']);
        } finally {
            putenv('MILPA_AGENT_BASIC_AUTH');
        }
    }

    /** Sin auth básica declarada no se inventa ningún encabezado. */
    public function testWithoutBasicAuthNoHeaderIsInvented(): void
    {
        putenv('MILPA_AGENT_BASIC_AUTH');

        $metodo = new \ReflectionMethod(new AgentOperations(new DIContainer()), 'extraHeaders');

        self::assertSame([], $metodo->invoke(new AgentOperations(new DIContainer())));
    }

    /**
     * Lo que el agente SABE de esta app antes de que nadie le pregunte.
     *
     * El prompt era una línea —«usa las herramientas y no inventes»— y eso dice qué se puede hacer sin
     * decir cómo está armada la app. Medido contra un modelo de verdad: a «quiero guardar en sqlite en
     * vez de json» contestó que creara un `SQLitePersistencePlugin` con `make plugin`. Inventó un
     * plugin que no existe para resolver algo que es una línea de `config/app.php`, y no estaba
     * desobedeciendo: estaba llenando un hueco. Un agente sin contexto no se calla, adivina.
     */
    public function testTheSystemPromptSaysHowThisAppIsBuilt(): void
    {
        $prompt = $this->promptDeSistema(new AgentOperations(new DIContainer()));

        self::assertStringContainsString('config/app.php', $prompt);
        self::assertStringContainsString('storage', $prompt);
        self::assertStringContainsString('sqlite', $prompt);
        self::assertStringContainsString('RepositoryFactory', $prompt);
        self::assertStringContainsString(
            'config/plugins.php',
            $prompt,
            'andamiar un plugin no lo enciende, y esa es la confusión más cara',
        );
        self::assertStringContainsString(
            'guidance',
            $prompt,
            'las guías que devuelven las herramientas son el siguiente paso real, no adorno',
        );
    }

    /** Lo que esta app en particular quiere que su agente sepa entra por `agent.instructions`. */
    public function testTheAppCanAddItsOwnInstructions(): void
    {
        $contenedor = new DIContainer();
        $contenedor->registerService(
            \Milpa\Runtime\Config::class,
            new \Milpa\Runtime\Config(['agent' => ['instructions' => 'Los precios de esta app van en centavos.']]),
        );

        $prompt = $this->promptDeSistema(new AgentOperations($contenedor));

        self::assertStringContainsString('van en centavos', $prompt);
    }

    /**
     * Y lo que cada plugin arrancado contribuye por `getPromptSections()` ATERRIZA en el prompt.
     *
     * Es la costura de siempre: vive en `ToolProviderInterface`, los stubs que este framework genera
     * traen su marcador `// {coa:tool-prompts}`, `PluginsManager` sabe juntarlas — y nadie las leía. Un
     * plugin que contribuye herramientas también contribuye lo que hay que saber para usarlas, y ese
     * texto se estaba tirando.
     */
    public function testEachPluginContributionLandsInThePrompt(): void
    {
        $agente = new class (new DIContainer()) extends AgentOperations {
            public function promptVisible(): string
            {
                return $this->systemPrompt();
            }

            /** @return list<string> */
            protected function promptSectionsOfPlugins(): array
            {
                return ['Los SKU de este plugin siempre traen guion.', '', '   '];
            }
        };

        $prompt = $agente->promptVisible();

        self::assertStringContainsString('Los SKU de este plugin siempre traen guion.', $prompt);
        // «lo base no se pierde» afirmado por ESTRUCTURA, no por idioma: el preámbulo base que
        // app-runtime antepone sobrevive a las secciones de los plugins. Antes se afirmaba la frase
        // literal 'Eres el agente de esta app Milpa' — que cambió a inglés en app-runtime 0.102 y no
        // es la ventana que este template resuelve; una prueba de template jamás debe fijar la copia
        // de una dependencia. Lo estable es que el aporte del plugin llega DESPUÉS de un base no vacío.
        self::assertGreaterThan(0, strpos($prompt, 'Los SKU de este plugin siempre traen guion.'), 'la sección del plugin va después del preámbulo base, no al inicio');

        // Y un separador vacío no es una sección: `PluginsManager` intercala cadenas vacías entre
        // plugins, y una que llegara al prompt dejaría un hueco donde el modelo espera contenido.
        //
        // Se afirma la PROPIEDAD y no un número. La versión anterior contaba cuatro secciones, y se
        // rompió el día que el prompt ganó una legítima —lo que la app trae puesto, que depende de
        // qué opt-ins estén instalados—. Un conteo fijo sobre algo que varía con el entorno obliga a
        // editar la prueba cada vez que el sistema crece bien, y una prueba que se edita por costumbre
        // deja de vigilar.
        foreach (explode("\n\n", $prompt) as $seccion) {
            self::assertNotSame('', trim($seccion), 'ninguna sección puede llegar vacía');
        }
        self::assertSame(trim($prompt), $prompt, 'sin relleno al final');
    }

    /** Se camina de verdad a los plugins arrancados: la app fresca no truena al armar su prompt. */
    public function testTheRealWalkOverBootedPluginsHolds(): void
    {
        $kernel = \App\Tests\Support\OperationsTest::bootedKernel();

        $prompt = $this->promptDeSistema(new AgentOperations($kernel->container()));

        // Estructura, no idioma: la caminata real produce un prompt no vacío que incluye el contexto
        // de la casa (la clave 'storage' del bloque de almacenamiento) — sin fijar la copia base de
        // app-runtime, que varía por versión e idioma.
        self::assertNotSame('', trim($prompt), 'la app fresca produce un prompt de sistema');
        self::assertStringContainsString('storage', $prompt);
    }

    private function promptDeSistema(AgentOperations $proveedor): string
    {
        return (string) (new \ReflectionMethod($proveedor, 'systemPrompt'))->invoke($proveedor);
    }

    /**
     * Provide the session explicitly without changing the kernel shared by other cases.
     *
     * @param \Closure(string): string                 $reply
     * @param array{maxTurns: int, keepLast: int}|null $compaction
     */
    private function sessionAgent(\Closure $reply, object $store, ?array $compaction = null, int $steps = 1): ScriptedAgent
    {
        putenv('ANTHROPIC_API_KEY=llave-de-prueba');
        $container = new DIContainer();
        $container->registerService(Kernel::class, \App\Tests\Support\OperationsTest::bootedKernel());
        $container->registerService('Milpa\Agent\SessionStore', $store);
        if ($compaction !== null) {
            $container->registerService(\Milpa\Runtime\Config::class, new \Milpa\Runtime\Config(['agent' => ['compaction' => $compaction]]));
        }

        return new ScriptedAgent($container, $reply, $steps);
    }

    /**
     * Sin `--session` se comporta EXACTAMENTE como antes.
     *
     * La memoria es opcional y no puede cambiar lo que ya funcionaba: quien sólo quiere preguntar algo
     * no tiene que aprender un concepto nuevo ni dejar un archivo en disco.
     */
    public function testWithoutASessionNothingIsRemembered(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $eventos = new InMemoryEventStore();
        $almacen = new SessionStore($eventos);
        $agente = $this->sessionAgent(static fn (string $p): string => 'listo', $almacen);

        $r = $this->llamar($agente, ['prompt' => 'hola']);

        // TODA CORRIDA ABRE SESIÓN, y es un cambio de propiedad, no un detalle.
        //
        // Antes esto afirmaba lo contrario: sin `--session` no se abría ninguna y el agente corría
        // sin dejar rastro. `plan` y `todo` se registran ATADAS a una sesión, así que aquel diseño
        // dejaba al PRIMER turno sin poder planear — justo el turno donde un plan sirve— y el prompt
        // se lo ordenaba igual (greenhouse evidence/0172, app-runtime v0.26.0).
        //
        // Rod, 2026-08-13: «el agente debe planear y el plan debe sobrevivir al agente, entre
        // sesiones, entre compactaciones… no es opcional planear.» El precio es que cada corrida deja
        // sesión en el almacén, y es lo que la vuelve inspeccionable con `agent:sessions`.
        self::assertTrue($r['ok']);
        self::assertArrayHasKey('session', $r, 'toda corrida reporta su sesión');
        self::assertCount(1, $almacen->ids(), 'y abre exactamente una');
    }

    /**
     * Con `--session`, los dos turnos quedan apendados y la siguiente vuelta los recibe.
     *
     * Es P16.1 entero: antes de esto el framework le pasaba `[]` de historial en cada llamada, así que
     * preguntarle dos cosas seguidas eran dos desconocidos.
     */
    public function testWithASessionBothTurnsAreRecordedAndComeBackAsHistory(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $agente = $this->sessionAgent(static fn (string $p): string => "contesté a: {$p}", $almacen);
        $primera = $this->llamar($agente, ['prompt' => 'me llamo Rod', 'session' => 's1']);
        self::assertTrue($primera['ok']);
        self::assertSame('s1', $primera['session']);
        self::assertSame([], $agente->histories[0], 'la primera vuelta no tiene pasado');

        $segunda = $this->llamar($agente, ['prompt' => '¿cómo me llamo?', 'session' => 's1']);
        self::assertTrue($segunda['ok']);

        // Lo que recibió el modelo la segunda vez: la pregunta y la respuesta de la primera.
        $historial = $agente->histories[1];
        self::assertCount(2, $historial);
        self::assertSame('me llamo Rod', $historial[0]['content']);
        self::assertSame('contesté a: me llamo Rod', $historial[1]['content']);

        // Y el stream tiene los cuatro turnos, que es lo que hace auditable la sesión.
        $sesion = $almacen->load('s1');
        self::assertNotNull($sesion);
        self::assertCount(4, $sesion->turns);
        self::assertSame('me llamo Rod', $sesion->goal, 'el primer prompt es el objetivo con el que se abrió');
    }

    /**
     * Una sesión que espera una respuesta NO se sigue por accidente.
     *
     * Seguirla sería contestar por el humano que no contestó — y peor, hacerlo en silencio: el agente
     * seguiría con la suposición que motivó la pregunta.
     */
    public function testASessionWaitingForAnAnswerRefusesToContinue(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $almacen->start('s1', 'migrar');
        self::assertTrue(class_exists(PendingQuestion::class));
        $almacen->ask('s1', new PendingQuestion('q1', '¿sqlite o mysql?', ['sqlite', 'mysql']));

        $agente = $this->sessionAgent(static fn (string $p): string => 'no debería llegar aquí', $almacen);
        $r = $this->llamar($agente, ['prompt' => 'sigue', 'session' => 's1']);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('is waiting for an answer', (string) $r['error']);
        self::assertStringContainsString('sqlite o mysql', (string) $r['error'], 'dice QUÉ se le preguntó');
    }

    /** Una sesión terminada tampoco: se abre otra, y la negativa dice cómo. */
    public function testAnEndedSessionRefusesAndSaysWhatToDo(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $almacen->start('s1', 'migrar');
        $almacen->end('s1', 'objetivo cumplido');

        $agente = $this->sessionAgent(static fn (string $p): string => 'x', $almacen);
        $r = $this->llamar($agente, ['prompt' => 'otra cosa', 'session' => 's1']);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('already ended', (string) $r['error']);
        self::assertStringContainsString('objetivo cumplido', (string) $r['error']);
        self::assertStringContainsString('--session', (string) $r['hint']);
    }

    /**
     * Lo que se le manda al modelo es la VENTANA, no todo el stream.
     *
     * Es lo que hace que compactar sirva de algo: el stream conserva los cuarenta turnos y el modelo
     * recibe un resumen más lo reciente. Sin esto, compactar sería un evento que nadie honra.
     */
    public function testWhatReachesTheModelIsTheWindowAndNotTheWholeStream(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $almacen->start('s1', 'una jornada larga');
        for ($i = 1; $i <= 10; ++$i) {
            $almacen->recordTurn('s1', 'user', "turno {$i}");
        }
        $sesion = $almacen->load('s1');
        self::assertNotNull($sesion);
        $almacen->compact('s1', 'ya se migraron tres entidades', $sesion->turns[7]['seq']);

        $agente = $this->sessionAgent(static fn (string $p): string => 'ok', $almacen);
        $this->llamar($agente, ['prompt' => 'sigue', 'session' => 's1']);

        $historial = $agente->histories[0];
        self::assertSame('system', $historial[0]['role']);
        self::assertStringContainsString('ya se migraron tres entidades', $historial[0]['content']);
        self::assertCount(3, $historial, 'el resumen más los dos turnos que no cubre');
    }

    /**
     * Corre la operación de este proveedor con esa entrada.
     *
     * @param array<string, mixed> $entrada
     *
     * @return array<string, mixed>
     */
    private function llamar(AgentOperations $proveedor, array $entrada): array
    {
        $handler = $this->operacionDe($proveedor)->handler;
        self::assertIsCallable($handler);

        /** @var array<string, mixed> $r */
        $r = $handler($entrada);

        return $r;
    }

    /**
     * `--mode` elige la autonomía al ABRIR la sesión.
     *
     * `ask` cuando no se dice: una sesión que empieza pidiendo permiso enseña qué va a hacer antes de
     * hacerlo. El default contrario pediría confianza antes de haberla ganado.
     */
    public function testTheModeCanBeChosenWhenTheSessionOpens(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $agente = $this->sessionAgent(static fn (string $p): string => 'ok', $almacen);

        $this->llamar($agente, ['prompt' => 'hola', 'session' => 's1', 'mode' => 'auto']);
        self::assertSame(AutonomyMode::Auto, $almacen->load('s1')?->mode);

        $this->llamar($agente, ['prompt' => 'hola', 'session' => 's2']);
        self::assertSame(AutonomyMode::Ask, $almacen->load('s2')?->mode, 'sin decir nada, ask');
    }

    /**
     * Un `--mode` sobre una sesión viva la cambia; NO decir nada no la regresa al default.
     *
     * El modo es de la sesión, no del comando. Heredar el default de cada invocación devolvería a
     * `ask` una sesión que alguien puso en `auto` a propósito — y lo haría en silencio, que es peor.
     */
    public function testAModeOnALiveSessionChangesItAndSilenceLeavesItAlone(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $agente = $this->sessionAgent(static fn (string $p): string => 'ok', $almacen);

        $load = $almacen->load(...);
        $this->llamar($agente, ['prompt' => 'uno', 'session' => 's1']);
        self::assertSame(AutonomyMode::Ask, $load('s1')?->mode);

        $this->llamar($agente, ['prompt' => 'dos', 'session' => 's1', 'mode' => 'auto']);
        self::assertSame(AutonomyMode::Auto, $load('s1')->mode);

        $this->llamar($agente, ['prompt' => 'tres', 'session' => 's1']);
        self::assertSame(AutonomyMode::Auto, $load('s1')->mode, 'el silencio no la regresa');
    }

    /**
     * Al pasarse del umbral, la sesión se compacta ANTES de preguntar — y se DICE.
     *
     * Antes, porque compactar después sería descubrir que la ventana no cabía cuando el proveedor ya
     * la rechazó. Y se dice porque es lo único de esta operación que cambia en silencio lo que el
     * modelo ve: una sesión que empieza a contestar distinto sin que nadie sepa por qué se depura
     * durante una hora.
     */
    public function testALongSessionIsCompactedBeforeAskingAndSaysSo(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $almacen->start('s1', 'una jornada larga');
        for ($i = 1; $i <= 30; ++$i) {
            $almacen->recordTurn('s1', 'user', "turno {$i}");
        }

        // Exercise the documented config keys through the real compactor.
        $agente = $this->sessionAgent(static fn (string $p): string => 'ok', $almacen, ['maxTurns' => 20, 'keepLast' => 5]);

        $r = $this->llamar($agente, ['prompt' => 'sigue', 'session' => 's1']);

        self::assertTrue($r['ok']);
        self::assertTrue($r['compacted'] ?? false, 'compactó, y lo dice');

        // Y lo que recibió el modelo es la ventana NUEVA: resumen + los recientes + el prompt de ahora.
        $historial = $agente->histories[0];
        self::assertSame('system', $historial[0]['role']);
        self::assertStringContainsString('una jornada larga', $historial[0]['content']);
        self::assertLessThan(30, \count($historial), 'la ventana se acortó');

        // El stream, en cambio, no perdió nada.
        $session = $almacen->load('s1');
        self::assertNotNull($session);
        self::assertCount(32, $session->turns, 'los 30 de antes, más la pregunta y la respuesta de ahora');
    }

    /** Por debajo del umbral no compacta, y no lo dice. */
    public function testAShortSessionIsNotCompacted(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $agente = $this->sessionAgent(static fn (string $p): string => 'ok', $almacen);

        $r = $this->llamar($agente, ['prompt' => 'hola', 'session' => 's1']);

        self::assertArrayNotHasKey('compacted', $r);
    }

    /**
     * La ventana de permiso sale de la config del host, y SIN default.
     *
     * Cuánto tiempo tiene un humano para contestar antes de que la sesión se declare muerta depende
     * de quién opera el agente — una guardia, una jornada, un fin de semana. Un número inventado en
     * el runtime mataría sesiones de gente que nunca lo eligió, así que sin declaración no hay plazo.
     *
     * Y una ventana ILEGIBLE tampoco se convierte en una inventada: se ignora. De los dos errores
     * posibles, adivinar es el caro — un typo en un archivo de configuración empezaría a matar
     * sesiones sin que nadie lo pidiera.
     */
    public function testThePermissionWindowComesFromConfigAndNeverGetsInvented(): void
    {
        $leer = static function (array $config): ?\DateInterval {
            $contenedor = new \Milpa\Container\DIContainer();
            $contenedor->registerService(\Milpa\Runtime\Config::class, new \Milpa\Runtime\Config($config));
            $ops = new AgentOperations($contenedor);
            $m = new \ReflectionMethod($ops, 'permissionWindow');

            return $m->invoke($ops);
        };

        self::assertNull($leer([]), 'sin declarar: sin plazo');
        self::assertNull($leer(['agent' => ['permissionWindow' => '']]), 'vacía: sin plazo');
        self::assertNull($leer(['agent' => ['permissionWindow' => 'mañana']]), 'ilegible: sin plazo, no inventada');

        $ventana = $leer(['agent' => ['permissionWindow' => 'PT8H']]);
        self::assertInstanceOf(\DateInterval::class, $ventana);
        self::assertSame(8, $ventana->h);
    }

    /**
     * CONTROL POSITIVO DE Q-P20-B: con la perilla encendida, el bucle SÍ recibe un tablero.
     *
     * Sin esta prueba la tanda no se puede leer. Si el cableado estuviera roto, el brazo de la
     * intervención correría idéntico al de control, la diferencia daría cero, y ese cero se leería
     * como «reproyectar el plan no sirve» — la conclusión más cara posible sobre un instrumento que
     * nunca se ejerció. ADR-0029 y ADR-0033: un cero de un instrumento no probado contra un caso
     * positivo no es un hallazgo, es silencio.
     *
     * Por eso la prueba trae su propio negativo, y por eso mira las TRES puertas: la perilla, la
     * sesión y el almacén. Cada una devuelve `null` por su cuenta, y las tres se ven igual desde
     * afuera.
     */
    public function testLaPerillaDeReproyeccionLlegaAlBucle(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\PlanBoard::class)) {
            OptIn::needs(...self::PLAN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());

        self::assertNotNull($this->tableroCon(true, 's1', $almacen), 'con la perilla encendida');
        self::assertNull($this->tableroCon(false, 's1', $almacen), 'apagada, nada');
        self::assertNull($this->tableroCon(true, '', $almacen), 'sin sesión, nada');
        self::assertNull($this->tableroCon(true, 's1', null), 'sin almacén, nada');
    }

    /**
     * Y EL TABLERO TRAE EL PLAN DE VERDAD, no un encabezado vacío.
     *
     * La perilla cableada y un tablero que siempre contesta `null` se ven idénticos desde el bucle.
     * Ésta es la mitad que falta del control: que lo que llega tenga adentro las tarjetas.
     */
    public function testElTableroTraeLasTarjetasDeLaSesion(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\PlanBoard::class)) {
            OptIn::needs(...self::PLAN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        $almacen->start('s2', 'un objetivo', \Milpa\Agent\AutonomyMode::Auto);

        $tablero = $this->tableroCon(true, 's2', $almacen);
        self::assertInstanceOf(\Milpa\AiGateway\PlanBoard::class, $tablero);
        self::assertNull($tablero->current(), 'sin plan ni tarjetas todavía, no hay qué reproyectar');

        self::assertTrue(class_exists(\Milpa\Agent\Todo::class) && class_exists(\Milpa\Agent\TodoStatus::class));
        self::assertTrue(class_exists(\Milpa\Agent\Evidence::class) && class_exists(\Milpa\Agent\EvidenceKind::class));
        $almacen->setPlan('s2', 'primero A, luego B');
        $almacen->setTodo('s2', new \Milpa\Agent\Todo('t1', 'hacer A', \Milpa\Agent\TodoStatus::InProgress));
        $almacen->setTodo('s2', new \Milpa\Agent\Todo('t2', 'hacer B'));

        $current = $tablero->current(...);
        $texto = $current();
        self::assertIsString($texto);
        self::assertStringContainsString('primero A, luego B', $texto);
        self::assertStringContainsString('hacer A', $texto);
        self::assertStringContainsString('en curso', $texto, 'el estado en palabras, no en símbolos');
        self::assertStringContainsString('pendiente', $texto);

        // LEE CADA VEZ. Si memorizara, reproduciría el defecto que arregla un nivel más abajo.
        // Un `done` ya no se escribe con `setTodo`: el WorkProtocol (agent 0.36+, decisions/0183) sólo
        // lo admite por la puerta sancionada `completeTodo`, con la Evidence que lo respalda — un
        // `setTodo(Done)` pelón lanza. Aquí basta una evidencia verificable; el tablero muestra «hecho».
        $almacen->completeTodo('s2', 't1', new \Milpa\Agent\Evidence(
            'e1',
            \Milpa\Agent\EvidenceKind::OperationOk,
            'hacer A quedó',
            't1',
        ));
        self::assertStringContainsString('hecho', (string) $current(), 'volvió a leer el stream');
    }

    private function tableroCon(bool $encendida, string $sesion, ?object $almacen): ?object
    {
        $contenedor = new \Milpa\Container\DIContainer();
        $contenedor->registerService(
            \Milpa\Runtime\Config::class,
            new \Milpa\Runtime\Config(['agent' => ['reprojectPlan' => $encendida]]),
        );

        $agent = new AgentOperations($contenedor);

        return (new \ReflectionMethod($agent, 'tableroDePlan'))->invoke($agent, $sesion, $almacen);
    }

    /**
     * EL CÓDIGO SE DEFIENDE DE SU PROPIO MANIFIESTO — la guarda que evita un fatal por vendor viejo.
     *
     * `PlanBoard` llegó en `milpa/ai-gateway` 0.8, y este archivo viaja con `composer create-project`:
     * convive con el vendor que su dueño tenga, no con el que su manifiesto pide. El
     * `conflict: <0.8` declara la exigencia y **no la garantiza**, porque nadie obliga a correr
     * `composer update`.
     *
     * Con la interfaz ausente, instanciar `SessionPlanBoard implements PlanBoard` sería un fatal. Esta
     * prueba fija que la guarda es `interface_exists` y no una comprobación que el análisis estático
     * pueda dar por cierta — no puede simular la ausencia de la interfaz (aquí siempre está), así que
     * verifica la única propiedad observable: que la guarda EXISTE en el camino.
     *
     * Ya pasó una vez, con `Operation::$namedTarget` en un clon real.
     */
    public function testElTableroSeDefiendeDeUnVendorSinLaInterfaz(): void
    {
        // SE LE PREGUNTA A LA CLASE DÓNDE VIVE, no se arma su ruta a mano.
        //
        // `dirname(__DIR__, 3) . '/milpa-app-runtime/src/...'` era cierto mientras el código vivía
        // al lado, en el monorepo. Desde que se mudó a `milpa/app-runtime` esa ruta sólo existe
        // AQUÍ: en el árbol exportado el archivo está en `vendor/`, y la prueba fallaba con
        // «false is of type string» — un `file_get_contents` de algo que no está, no un defecto del
        // código que dice medir. Es la tercera vez en esta mudanza que una ruta cableada sobrevive
        // al lugar para el que se escribió.
        $archivo = (new \ReflectionClass(AgentOperations::class))->getFileName();
        self::assertIsString($archivo);
        $fuente = file_get_contents($archivo);
        self::assertIsString($fuente);

        self::assertStringContainsString(
            'interface_exists(PlanBoard::class)',
            $fuente,
            'sin esta guarda, un ai-gateway anterior a 0.8 da fatal al instanciar el adaptador',
        );

        // Y EL PARÁMETRO NOMBRADO NO SE PASA CUANDO NO HAY TABLERO. Contra un 0.7, `planBoard: null`
        // truena con «Unknown named parameter» en CADA vuelta — no cuando hay plan, siempre.
        self::assertStringNotContainsString(
            'planBoard: $tablero',
            $fuente,
            'el parámetro nombrado sólo puede viajar cuando la versión que lo acepta está instalada',
        );
    }

    /**
     * INTERRUMPIR NO ES FALLAR — la vuelta se detiene y la sesión queda viva y retomable.
     *
     * El trabajo hecho hasta ahí ya está en el stream: cada llamada se apenda al ocurrir. Devolverlo
     * como error sugeriría que hay algo que arreglar, y lo que hay es una decisión del humano.
     */
    public function testAnInterruptedTurnIsReportedAsADecisionNotAFailure(): void
    {
        if (!class_exists(SessionStore::class)
            || !class_exists(InMemoryEventStore::class)
            || !class_exists(AutonomyMode::class)
            || !interface_exists(\Milpa\AiGateway\OptionTable::class)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $almacen = new SessionStore(new InMemoryEventStore());
        self::assertTrue(class_exists(\Milpa\AiGateway\RunInterrupted::class));
        $interrupted = \Milpa\AiGateway\RunInterrupted::porElHumano(3);
        $agente = $this->sessionAgent(static fn (string $prompt): never => throw $interrupted, $almacen, steps: 3);

        $r = $this->llamar($agente, ['prompt' => 'construye todo', 'session' => 'interrumpida']);

        self::assertTrue($r['ok'], 'no es un error');
        self::assertTrue($r['interrupted'] ?? false);
        self::assertArrayNotHasKey('error', $r);
        self::assertSame(3, $r['steps'] ?? 0, 'dice cuánto alcanzó a hacer');
        self::assertStringContainsString('ask it to continue', (string) ($r['hint'] ?? ''));

        // LA SESIÓN SIGUE VIVA. Quedó apendado que se interrumpió, y nada la cerró: la vuelta
        // siguiente continúa desde donde estaba, que es todo el punto de poder interrumpir.
        $sesion = $almacen->load('interrumpida');
        self::assertNotNull($sesion);
        self::assertTrue($sesion->isRunnable(), 'se puede seguir');
        self::assertNull($sesion->endedBecause, 'y no terminó');
        // THE STREAM REMEMBERS IT AS A FACT, not as a line in the model's mouth (greenhouse
        // decisions/0466): an interruption is how the run ended, so it is `session.run_terminated`
        // with its reason, and no assistant turn claims the model said it.
        $terminal = array_values(array_filter(
            $almacen->stream('interrumpida'),
            static fn ($event): bool => $event->type === 'session.run_terminated',
        ));
        self::assertCount(1, $terminal, 'the stream remembers it');
        self::assertSame('interrupted', $terminal[0]->payload['reason'] ?? null);
        self::assertSame([], array_values(array_filter(
            $sesion->turns,
            static fn (array $turn): bool => $turn['role'] === 'assistant',
        )), 'and nobody put it in the model\'s mouth');
    }

    /**
     * EL PROMPT LLEVA LO QUE LA APP DECIDIÓ QUE LLEVE, y cada modo pone una cosa distinta.
     *
     * `agent.architectureSummary` es la perilla que Q-P17 midió: el estado derivado fija por dónde
     * empieza el agente, y los tres modos existen porque cada uno cuesta distinto en contexto.
     * `agent.planInstruction` es la de Q-P20-B — apagada, el agente no escribe un plan nunca.
     */
    public function testTheSystemPromptCarriesWhatTheAppDeclared(): void
    {
        // ESTRUCTURA, NO IDIOMA: la instrucción de plan la redacta app-runtime, y su copia cambia por
        // versión e idioma (era 'Escribe un plan'; en app-runtime 0.102 va en inglés). Un template no
        // fija la copia de una dependencia — afirma que el FLAG la hace viajar o no: con el flag apagado
        // el prompt es distinto (y más corto) que con el flag puesto.
        $sinNada = $this->promptCon(['planInstruction' => false]);
        $conPlan = $this->promptCon([]);
        self::assertNotSame($sinNada, $conPlan, 'el flag de plan cambia el prompt');
        self::assertLessThan(\strlen($conPlan), \strlen($sinNada), 'apagado, la instrucción de plan no viaja');

        // NO SE LE ORDENA LO QUE NO SE LE DIO. La orden de plan nombra `plan` y `todo`; en un app donde
        // no se registran, no viajan (greenhouse evidence/0172, app-runtime v0.25.0). Estructural: sin
        // herramientas el prompt difiere del que sí las lleva, sin nombrar la copia.
        if ((new \ReflectionMethod(AgentOperations::class, 'systemPrompt'))->getNumberOfParameters() > 0) {
            $sinHerramientas = $this->promptCon([], herramientas: []);
            self::assertNotSame($conPlan, $sinHerramientas, 'sin las herramientas, la orden de plan no se manda');
        }

        $puntero = $this->promptCon(['architectureSummary' => 'pointer']);
        self::assertNotSame($conPlan, $puntero, 'el modo cambia lo que se manda');

        $propias = $this->promptCon(['instructions' => 'Esta app habla de inventarios.']);
        self::assertStringContainsString('Esta app habla de inventarios.', $propias, 'lo de la app viaja tal cual');
    }

    /**
     * El prompt del sistema con esta configuración de `agent.*`.
     *
     * @param array<string, mixed> $agente
     */
    /**
     * @param array<string, mixed> $agente
     * @param list<string>         $herramientas
     */
    private function promptCon(array $agente, array $herramientas = ['plan', 'todo']): string
    {
        $contenedor = new \Milpa\Container\DIContainer();
        $contenedor->registerService(
            \Milpa\Runtime\Config::class,
            new \Milpa\Runtime\Config(['agent' => $agente]),
        );

        $operaciones = new class ($contenedor) extends AgentOperations {
            /**
             * EL ESQUELETO CONVIVE CON EL VENDOR QUE SU DUEÑO TENGA, no con el que su manifiesto
             * pide. `systemPrompt()` ganó un parámetro en app-runtime v0.25.0, y llamarlo con
             * argumentos contra un vendor anterior es un fatal en CADA corrida — el mismo modo de
             * falla que este archivo ya documenta para `planBoard`.
             *
             * @param list<string> $herramientas las que de verdad viajan en la corrida
             */
            public function prompt(array $herramientas = []): string
            {
                $recibeHerramientas = (new \ReflectionMethod($this, 'systemPrompt'))->getNumberOfParameters() > 0;

                return $recibeHerramientas ? $this->systemPrompt($herramientas) : $this->systemPrompt();
            }
        };

        return $operaciones->prompt($herramientas);
    }

    /**
     * EL AGENTE VE LA ARQUITECTURA QUE ESTA APP DECLARA, derivada de los plugins que arrancaron.
     *
     * No de una constante ni de un archivo aparte: sale de los `PluginMetadata` de lo que el kernel
     * booteó. Un catálogo que se lleva a mano envejece sin que nadie lo note, y el agente contestaría
     * sobre una app que ya no existe.
     */
    public function testTheArchitectureIsDerivedFromThePluginsThatBooted(): void
    {
        $kernel = \App\Tests\Support\OperationsTest::bootedKernel();

        $agente = new class ($kernel->container()) extends AgentOperations {
            /** @return list<\Milpa\Attributes\PluginMetadata> */
            public function metas(): array
            {
                return $this->pluginMetadata();
            }

            public function reporte(): ?\Milpa\Resolver\Report\ResolutionReport
            {
                return $this->architectureReport();
            }

            /** @return list<string> */
            public function capacidades(): array
            {
                return $this->providedCapabilities();
            }
        };

        $metas = $agente->metas();
        self::assertNotSame([], $metas, 'la app de prueba trae plugins');
        foreach ($metas as $meta) {
            self::assertNotSame('', $meta->name, 'cada uno se nombra');
        }

        // EL REPORTE NO REVIENTA aunque el grafo esté como esté. Es contexto para el agente, no un
        // gate: una app con el grafo roto tiene MÁS necesidad de que el agente pueda mirarla, no
        // menos, así que aquí un fallo se traga y se contesta `null`.
        $agente->reporte();

        $capacidades = $agente->capacidades();
        foreach ($capacidades as $c) {
            self::assertNotSame('', $c);
        }
    }

    /**
     * SIN KERNEL NO HAY PLUGINS QUE MIRAR, y eso se contesta vacío en vez de reventar.
     *
     * `pluginMetadata()` se llama al armar el prompt. Un contenedor sin kernel —una prueba, un
     * arranque a medias— no puede enumerar plugins, y hacerlo fallar ahí dejaría al agente sin poder
     * contestar nada por una razón que no tiene que ver con lo que se le preguntó.
     */
    public function testWithoutAKernelThereAreNoPluginsAndThatIsFine(): void
    {
        $agente = new class (new \Milpa\Container\DIContainer()) extends AgentOperations {
            /** @return list<\Milpa\Attributes\PluginMetadata> */
            public function metas(): array
            {
                return $this->pluginMetadata();
            }

            public function reporte(): ?\Milpa\Resolver\Report\ResolutionReport
            {
                return $this->architectureReport();
            }
        };

        self::assertSame([], $agente->metas());
        self::assertNull($agente->reporte(), 'sin plugins que resolver, no hay reporte que dar');
    }

    /**
     * AN OPERATOR'S `deny` REALLY WITHDRAWS THE TOOL.
     *
     * The mechanism was complete but only a delegating parent could reach it: whoever ran the agent
     * by hand had no way to contain a reviewer other than asking in prose — precisely what this house
     * measured does not govern. This anchors that the withdrawal reaches the table the model sees.
     */
    public function testAnOperatorDenyReachesTheTableTheModelSees(): void
    {
        if (!interface_exists(\Milpa\AiGateway\OptionTable::class) || !OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $agente = $this->tableAgent();

        $r = $this->llamar($agente, ['prompt' => 'revisa', 'session' => 'rev-test', 'deny' => 'make,plugins_enable']);

        self::assertTrue($r['ok']);
        $vista = $agente->table;
        self::assertInstanceOf(\Milpa\AiGateway\OptionTable::class, $vista, 'an explicit deny must bring a table even when the app leaves automatic withdrawal off');
        self::assertTrue($vista->wasRemoved('make'));
        self::assertTrue($vista->wasRemoved('plugins_enable'));
        self::assertFalse($vista->wasRemoved('plugins_list'), 'only what was asked for goes away');
        self::assertStringContainsString('not in your catalogue', $agente->prompt, 'the fact changes the world; the sentence tells it why');
    }

    /**
     * AND WITHOUT A SESSION IT REFUSES, rather than pretending it contained anything.
     *
     * The table lives in the session: without one the prohibition would not survive the first step.
     * Ignoring it silently would be worse than not having the mechanism — whoever typed it walks away
     * believing they are contained.
     */
    public function testWithoutASessionADenyIsRefusedInsteadOfIgnored(): void
    {
        if (!OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $agente = $this->agenteQueContesta(static fn (string $p): string => 'should never get here');
        $r = $this->llamar($agente, ['prompt' => 'revisa', 'deny' => 'make']);

        // UN `deny` YA NO NECESITA QUE LE DES SESIÓN, porque siempre hay una donde anotarlo.
        //
        // Este caso existía porque negar una herramienta es una decisión que hay que poder auditar, y
        // sin sesión no había dónde escribirla: rehusar era más honesto que ignorar. Con sesión
        // acuñada en toda corrida, el motivo desapareció y la negativa se registra.
        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertArrayHasKey('session', $r, 'la negativa queda anotada en una sesión');
    }

    /** Record the options and prompt actually delivered to the model. */
    private function tableAgent(): ScriptedAgent
    {
        putenv('ANTHROPIC_API_KEY=llave-de-prueba');

        return new ScriptedAgent($this->agentContainer(), static fn (string $prompt): string => 'listo');
    }

    /**
     * WITHDRAWAL BY EFFECT CLASS COVERS WHAT A LIST OF NAMES FORGETS.
     *
     * Q-P20-P measured the leak: with five tools denied by name, 3/3 runs reached for `plugins.lock`
     * — mutating, and not on the list. This anchors that `mutating` as a CLASS takes it, that reads
     * survive, and that the session bookkeeping is not swept up with it.
     */
    public function testDenyingAnEffectClassTakesTheOperationsNobodyNamed(): void
    {
        if (!interface_exists(\Milpa\AiGateway\OptionTable::class) || !OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $agente = $this->tableAgent();

        $r = $this->llamar($agente, ['prompt' => 'revisa', 'session' => 'eff-test', 'denyEffects' => 'mutating']);

        self::assertTrue($r['ok']);
        $vista = $agente->table;
        self::assertInstanceOf(\Milpa\AiGateway\OptionTable::class, $vista);
        self::assertTrue($vista->wasRemoved('plugins_lock'), 'the leak Q-P20-P found must be covered by the class');
        self::assertTrue($vista->wasRemoved('plugins_enable'));
        self::assertFalse($vista->wasRemoved('plugins_list'), 'reading is not mutating');
        self::assertFalse($vista->wasRemoved('plan'), 'the session notebook is not swept up: taking it away makes the agent illegible, not safer');
    }

    /**
     * AND AN UNDECLARED OPERATION IS DENIED, not waved through.
     *
     * `Unknown` ranks ABOVE known-bad by construction. The opposite reading — undeclared means
     * harmless — turns every operation nobody classified into the next `plugins.lock`.
     */
    public function testAnOperationWithUnknownEffectsIsDenied(): void
    {
        $sin = new \Milpa\Command\Operation(
            name: 'mystery',
            description: 'nobody classified this',
            handler: static fn (): array => [],
        );

        self::assertSame(\Milpa\Command\Effect\Mutation::Unknown, $sin->effectCeiling()->mutation);
        self::assertNotSame(\Milpa\Command\Effect\Mutation::None, $sin->effectCeiling()->mutation);
    }

    /**
     * CONTAINMENT BY EFFECT IS SURVIVABLE EXACTLY WHERE THE CATALOGUE WAS CLASSIFIED.
     *
     * Measured 2026-08-05 on a fixture running published packages: 25 of 25 operations ceilinged at
     * `Unknown`, so «withdraw what mutates» withdrew all 25 — reads included. The withdrawal is not
     * softened, because unknown never reduces controls; what this anchors is that the CAUSE gets
     * named. An agent that comes back empty because nobody classified the catalogue looks exactly
     * like a broken agent, and whoever typed the flag would go looking anywhere but at the reason.
     */
    public function testAClassifiedCatalogueSurvivesContainmentByEveryClassAtOnce(): void
    {
        if (!interface_exists(\Milpa\AiGateway\OptionTable::class) || !OptIn::has(...self::RUN)) {
            OptIn::needs(...self::RUN);
            return;
        }

        $agente = $this->tableAgent();

        // Every class at once takes everything: nothing survives `mutating` ∪ `external` ∪
        // `irreversible` ∪ `authority` once `Unknown` is on the deny side of each.
        $r = $this->llamar($agente, [
            'prompt' => 'revisa',
            'session' => 'vacio-test',
            'denyEffects' => 'mutating,external,irreversible,authority',
        ]);

        // AND ON THIS CATALOGUE IT DOES NOT FIRE, which is the other half of the finding: the four
        // classes at once still leave the agent something to read, because this catalogue IS
        // classified. Containment by effect is survivable exactly where the classification was done —
        // and that is a property of the catalogue, not of the flag.
        self::assertTrue($r['ok'], 'a classified catalogue survives containment by every class at once');
        self::assertStringContainsString('revisa', $agente->prompt);
        $vista = $agente->table;
        self::assertInstanceOf(\Milpa\AiGateway\OptionTable::class, $vista);
        self::assertFalse($vista->wasRemoved('plugins_list'), 'a pure read survives all four classes: no mutation, no externality, reversible, read authority');
        self::assertTrue($vista->wasRemoved('plugins_enable'));
    }
}
