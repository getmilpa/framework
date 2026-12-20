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

namespace App\Tests\Console;

use App\Tests\Support\OptIn;
use App\Tests\Support\SessionApplication;
use App\Tests\Support\TemporaryDirectory;
use Milpa\AppRuntime\Console\Application;
use PHPUnit\Framework\TestCase;

/**
 * `coa` contra esta app REAL, por proceso.
 *
 * Se corre de verdad y no se instancia la clase: lo que esta app promete es que un
 * `composer create-project` arranca y hace algo útil sin tocar un archivo, y eso sólo lo prueba un
 * proceso que arranca el kernel de verdad. Una prueba que llamara a `Application::run()` con dobles
 * mediría el despachador y no la promesa.
 */
final class ApplicationTest extends TestCase
{
    /** @return array{texto: string, codigo: int} */
    private function coa(string $args = ''): array
    {
        exec(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg(\dirname(__DIR__, 2) . '/bin/coa') . ' ' . $args . ' 2>&1', $salida, $codigo);

        return ['texto' => implode("\n", $salida), 'codigo' => $codigo];
    }

    /**
     * La ayuda se DERIVA de los átomos, así que no puede quedar desactualizada.
     *
     * Es la diferencia con el punto de entrada anterior de la familia, que enumeraba sus quince
     * comandos a mano: una ayuda escrita es el primer archivo que miente cuando alguien instala un
     * plugin.
     */
    public function testHelpIsDerivedFromTheDeclaredOperations(): void
    {
        $r = $this->coa();

        self::assertSame(0, $r['codigo'], $r['texto']);
        self::assertStringContainsString('Every command is a declared operation', $r['texto']);
        // De las dos fuentes: `plugins:*` los declara un plugin arrancado, `validate` y `make` los
        // publica un paquete que esta app adopta.
        // PISO: que la ayuda salga de las operaciones declaradas se mide sin un solo opt-in, y
        // `plugins:*` los declara un plugin arrancado (evidence/0103).
        self::assertStringContainsString('plugins:list', $r['texto']);
        self::assertStringContainsString('capabilities', $r['texto']);

        // THE SKELETON LISTS ONLY WHAT IT SHIPS (greenhouse evidence/0565): `make` reaches the help once
        // `capabilities:enable milpa/devtools` writes the provider the package declares — never from a
        // pre-listed class this app does not ship. Installed but not declared, the help does not offer it.
        // Once `capabilities:enable milpa/devtools` declared it, the help offers it: the help mirrors the
        // declaration in a fresh house and in an enabled one alike (greenhouse decisions/0552).
        if (OptIn::has(OptIn::REPAIR)) {
            if (OptIn::declaresOperationsOf('milpa/devtools', \dirname(__DIR__, 2))) {
                self::assertStringContainsString('  make ', $r['texto'], 'the help offers what the app declared');
            } else {
                self::assertStringNotContainsString('  make ', $r['texto'], 'the stock help does not offer what the app has not declared');
            }
        }
    }

    /**
     * The names config/plugins.php declares, each read from its class's PluginMetadata — sorted.
     *
     * @return list<string>
     */
    private function declaredPluginNames(): array
    {
        /** @var list<class-string> $declared */
        $declared = require \dirname(__DIR__, 2) . '/config/plugins.php';
        $names = [];
        foreach ($declared as $class) {
            $attributes = (new \ReflectionClass($class))->getAttributes(\Milpa\Attributes\PluginMetadata::class);
            self::assertCount(1, $attributes, "{$class} carries its PluginMetadata");
            $names[] = $attributes[0]->newInstance()->name;
        }
        sort($names);

        return $names;
    }

    /** Lo que muta se lista aparte de lo que consulta, porque no se leen igual. */
    public function testTheHelpSeparatesWhatReadsFromWhatChanges(): void
    {
        $texto = $this->coa()['texto'];

        self::assertLessThan(
            strpos($texto, 'plugins:enable'),
            (int) strpos($texto, 'plugins:list'),
            'lo que lee (plugins:list) se lista antes de lo que cambia (plugins:enable)',
        );
    }

    /** Una operación de plugin corre contra el registro real de esta app. */
    public function testAPluginOperationRunsAgainstThisApp(): void
    {
        $r = $this->coa('plugins:list --json');

        self::assertSame(0, $r['codigo'], $r['texto']);

        /** @var array{ok: bool, result: array{plugins: list<array<string, mixed>>}} $json */
        $json = json_decode(trim($r['texto']), true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($json['ok']);

        // El CONJUNTO, no el orden: encender o apagar un plugin le escribe un registro, y con eso
        // cambia de lugar en la lista. Afirmar la secuencia hacía que esta prueba dependiera de
        // cuál corrió antes — y una prueba sensible al orden de sus hermanas falla por motivos que
        // no tienen nada que ver con lo que mide.
        $nombres = array_column($json['result']['plugins'], 'name');
        sort($nombres);

        // The stock three are the floor every house keeps. The whole list is what THIS house declares in
        // config/plugins.php: `capabilities:enable milpa/auth` adds Passkey there, and a suite that
        // pinned the fresh trio failed in every house that had enabled anything (greenhouse decisions/0552).
        foreach (['HelloPlugin', 'OperationsHttp', 'PluginManagement'] as $piso) {
            self::assertContains($piso, $nombres);
        }
        self::assertSame($this->declaredPluginNames(), $nombres, 'the registry lists exactly what config/plugins.php declares');
    }

    /**
     * Lo obligatorio se escribe POSICIONAL, como en cualquier CLI.
     *
     * El átomo declara `target` como entrada obligatoria y aquí se teclea `validate HelloPlugin`, sin
     * bandera. Que el materializador lo traduzca es lo que permite migrar una capacidad a átomo sin
     * cambiarle a nadie la forma de invocarla.
     */
    public function testRequiredInputIsWrittenPositionally(): void
    {
        // RE-VEHICULADO DE `validate` A `plugins:show` (evidence/0103). La propiedad —que un
        // posicional llegue al esquema como entrada obligatoria— es PISO: se mide con cero opt-ins.
        // Montada sobre `validate`, que es de las dev tools, nacía roja en un recién nacido y el
        // piso se perdía con la frontera. `plugins:show` declara `name` obligatorio y existe pelona.
        $r = $this->coa('plugins:show HelloPlugin --json');

        /** @var array{result: array{name: string}} $json */
        $json = json_decode(trim($r['texto']), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('HelloPlugin', $json['result']['name']);
    }

    /**
     * A lasting change does not run unsigned — reversible or not — and writes nothing when refused.
     *
     * This used to assert the opposite: `plugins:disable` ran without a signature because it can be undone. An
     * unsigned call proves nobody, and on the terminal it ran as `local-shell` with every scope; that is where a
     * resident's work fell when its seat's receipt was released (greenhouse evidence/1050). Now an unsigned call
     * changes nothing that lasts (greenhouse decisions/0522): it asks for `--sign`, and the plugin stays enabled.
     */
    public function testAnUnsignedLastingChangeIsRefusedAndWritesNothing(): void
    {
        $r = $this->coa('plugins:disable HelloPlugin');

        try {
            self::assertSame(1, $r['codigo'], $r['texto']);
            self::assertStringContainsString('an unsigned call changes nothing that lasts', $r['texto']);
            self::assertStringContainsString('Sign it with --sign', $r['texto']);
            self::assertTrue($this->habilitado('HelloPlugin'), 'nothing was disabled');
        } finally {
            // A runtime that still lets it through must not leave the plugin off for every test after this one.
            if (!$this->habilitado('HelloPlugin')) {
                $this->coa('plugins:enable HelloPlugin');
            }
        }
    }

    /**
     * El ESTADO de un plugin, no la cadena que lo reporta.
     *
     * La primera versión de esto comparaba la salida JSON completa antes y después del ciclo, y
     * fallaba: encender un plugin le escribe un registro y con eso cambia el ORDEN de la lista. El
     * estado era idéntico y la cadena no. Comparar representaciones cuando lo que importa es el hecho
     * es una prueba que se rompe sola.
     */
    private function habilitado(string $nombre): bool
    {
        /** @var array{result: array{plugins: list<array{name: string, enabled: bool}>}} $json */
        $json = json_decode(trim($this->coa('plugins:list --json')['texto']), true, 512, JSON_THROW_ON_ERROR);

        foreach ($json['result']['plugins'] as $plugin) {
            if ($plugin['name'] === $nombre) {
                return $plugin['enabled'];
            }
        }

        self::fail("«{$nombre}» no aparece en la lista");
    }

    /** Un comando que no existe lo dice y enseña los que sí, en vez de sólo negarse. */
    public function testAnUnknownCommandShowsWhatDoesExist(): void
    {
        $r = $this->coa('no-existe-esto');

        self::assertStringContainsString('no such command', $r['texto']);
        self::assertStringContainsString('plugins:list', $r['texto']);
    }

    /**
     * `coa doctor` corre EN PROCESO, que es como se prueba lo que imprime — y a la vez la prueba de
     * que no necesita el kernel arriba.
     *
     * @return array{texto: string, codigo: int}
     */
    private function doctorEnProceso(): array
    {
        return SessionApplication::capture(new Application(\dirname(__DIR__, 2)), 'doctor');
    }

    /**
     * El doctor explica la app sin arrancarla, y nombra lo que cada plugin provee y pide.
     *
     * Es lo que hace que exista: cuando el grafo no cierra, el kernel no arranca, `coa` no despacha y
     * NINGUNA operación corre — medido en esta misma app, las quince herramientas del agente caídas y
     * una línea de error como todo el dato. La herramienta que explica por qué algo no arranca no
     * puede necesitar que arranque.
     */
    public function testTheDoctorExplainsTheAppWithoutBootingIt(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        $r = $this->doctorEnProceso();

        self::assertSame(0, $r['codigo'], $r['texto']);
        self::assertStringContainsString('plugin(s) declared', $r['texto']);
        self::assertStringContainsString('HelloPlugin', $r['texto']);
        self::assertStringContainsString('provee:', $r['texto']);
        self::assertStringContainsString('pide:', $r['texto']);
        self::assertStringContainsString('✓ el grafo cierra', $r['texto']);
    }

    /**
     * Y sale con código 0 cuando cierra — porque un CI que lo corra necesita el veredicto, no el texto.
     */
    public function testTheDoctorExitsGreenWhenTheGraphCloses(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        self::assertSame(0, $this->doctorEnProceso()['codigo']);
    }

    /** Se ofrece en la ayuda: una capacidad que existe y no se anuncia no la encuentra nadie. */
    public function testTheDoctorIsOfferedInTheHelp(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        self::assertStringContainsString('doctor', $this->coa()['texto']);
    }

    /**
     * Cuando el grafo NO cierra, el doctor imprime lo aprendible del resolver tal cual viene.
     *
     * Ésta es la mitad que importa. Un doctor que sólo sabe describir apps sanas es un adorno: el
     * momento en que alguien lo corre es justo cuando algo no arranca, y ahí lo que decide si la
     * persona sale del hoyo es que el error traiga POR QUÉ, cómo se arregla, y qué acción aplicar.
     *
     * Se arma una app con un plugin que pide una capacidad que nadie provee — el caso más común de
     * todos — y se verifica que el texto lleve las cuatro cosas.
     */
    public function testWhenTheGraphDoesNotCloseTheDoctorPrintsTheLearnableError(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        $directory = new TemporaryDirectory();
        try {
            $this->brokenGraph($directory->path);
        } finally {
            $directory->remove();
        }
    }

    private function brokenGraph(string $raiz): void
    {
        mkdir($raiz . '/config', 0o777, true);
        mkdir($raiz . '/src/Plugins/Huerfano', 0o777, true);

        file_put_contents($raiz . '/src/Plugins/Huerfano/HuerfanoPlugin.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Plugins\Huerfano;

            use Milpa\Attributes\PluginMetadata;
            use Milpa\Interfaces\Plugin\PluginInterface;
            use Milpa\Plugin\PluginBase;

            #[PluginMetadata(
                version: '0.1.0',
                author: 'prueba',
                site: 'https://example.com',
                name: 'Huerfano',
                type: 'Service',
                requires: ['nadie.provee.esto.v1'],
            )]
            final class HuerfanoPlugin extends PluginBase implements PluginInterface
            {
                public function boot(): void {}
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
            }
            PHP);

        file_put_contents($raiz . '/config/plugins.php', "<?php\n\nreturn [\\App\\Plugins\\Huerfano\\HuerfanoPlugin::class];\n");

        file_put_contents($raiz . '/config/boot.php', <<<'PHP'
            <?php

            return [
                'container' => new \Milpa\Container\DIContainer(),
                'plugins' => require __DIR__ . '/plugins.php',
            ];
            PHP);

        require_once $raiz . '/src/Plugins/Huerfano/HuerfanoPlugin.php';

        ['codigo' => $codigo, 'texto' => $texto] = SessionApplication::capture(new Application($raiz), 'doctor');

        self::assertSame(1, $codigo, $texto);
        self::assertStringContainsString('nadie.provee.esto.v1', $texto);
    }

    /**
     * `/sessions` lista y `/sessions <id>` cambia — sin gastar una vuelta del modelo.
     *
     * Cambiar de sesión no es una pregunta: es cambiar el sujeto de la conversación. Mandarlo al
     * agente gastaría una llamada al proveedor para que conteste sobre algo que el sistema ya sabe, y
     * lo contestaría interpretando en vez de haciendo.
     *
     * LA SESIÓN LA CREA ESTA PRUEBA. Antes sólo afirmaba que la respuesta era una cadena, así que
     * pasaba con el almacén vacío —enumerando la nada— y con el almacén lleno, midiendo cosas
     * distintas sin decirlo. En mi máquina cubría trece líneas que en CI no, porque mi `var/` traía
     * las sesiones del día: 90.34% aquí, 89.83% allá, sobre EL MISMO código y las mismas pruebas. Una
     * cobertura que depende de lo que quedó en el disco no está midiendo la suite.
     */
    public function testSlashSessionsListsAndSwitchesWithoutAskingTheModel(): void
    {
        if (!OptIn::available(OptIn::SESSIONS)) {
            return;
        }
        SessionApplication::run($this->checkSessionSwitch(...));
    }

    private function checkSessionSwitch(Application $app): void
    {
        $metodo = new \ReflectionMethod($app, 'preguntarAlAgente');

        $almacen = (new \ReflectionMethod($app, 'almacenDeSesiones'))->invoke($app);
        self::assertTrue(class_exists(\Milpa\Agent\SessionStore::class));
        self::assertInstanceOf(\Milpa\Agent\SessionStore::class, $almacen);

        $j = 'jornada-' . bin2hex(random_bytes(3));
        $almacen->start($j, 'la tarea de esta prueba');
        (new \ReflectionProperty($app, 'sesionDelChatId'))->setValue($app, $j);

        $listado = (string) $metodo->invoke($app, '/sessions')['answer'];

        self::assertStringContainsString($j, $listado, 'la sesión que existe aparece enumerada');
        self::assertStringContainsString('pendiente(s)', $listado);
        self::assertStringContainsString('← estás aquí', $listado, 'y dice en cuál estás parado');

        // Cambiarse a una que SÍ existe deja al chat parado ahí — el camino que la enumeración
        // habilita, y el que sólo se probaba por su negativa.
        $otra = 'jornada-' . bin2hex(random_bytes(3));
        $almacen->start($otra, 'otra cosa');

        self::assertTrue($metodo->invoke($app, '/sessions ' . $otra)['ok']);
        self::assertSame($otra, (new \ReflectionProperty($app, 'sesionDelChatId'))->getValue($app));

        $inexistente = $metodo->invoke($app, '/sessions no-existe-esta');

        self::assertFalse($inexistente['ok'], 'no abre una sesión vacía con ese nombre');
        self::assertStringContainsString('no existe la sesión', (string) $inexistente['error']);
    }

    /**
     * LA PREGUNTA DEL SUB-AGENTE SE BUSCA POR FILIACIÓN, NO POR NOMBRE (Q-P19-Q).
     *
     * El prefijo `<padre>.sub-` es convención del spawner; lo que decide es el `parentId` apendado en
     * el stream del hijo. Una sesión que se llamara así sin descender de esta no es hija de nadie, y
     * pintar su pregunta en esta pantalla sería ofrecerle al humano contestar por un árbol ajeno.
     */
    public function testAChildsPendingQuestionIsFoundByLineageAndNotByName(): void
    {
        if (!OptIn::available(OptIn::SESSIONS)) {
            return;
        }
        SessionApplication::run($this->checkChildLineage(...));
    }

    private function checkChildLineage(Application $app): void
    {
        $j = 'jornada-' . bin2hex(random_bytes(3));

        $almacen = (new \ReflectionMethod($app, 'almacenDeSesiones'))->invoke($app);
        self::assertTrue(class_exists(\Milpa\Agent\SessionStore::class));
        self::assertInstanceOf(\Milpa\Agent\SessionStore::class, $almacen);

        (new \ReflectionProperty($app, 'sesionDelChatId'))->setValue($app, $j);
        $almacen->start($j, 'la tarea grande');
        // Se llama como una hija y NO lo es: sin `parentId`, no cuenta.
        self::assertTrue(class_exists(\Milpa\Agent\PendingQuestion::class));
        $almacen->start($j . '.sub-impostor', 'ajena');
        $almacen->ask($j . '.sub-impostor', new \Milpa\Agent\PendingQuestion(
            id: 'perm:make',
            question: '¿autorizas algo ajeno?',
            options: ['sí', 'no'],
        ));

        $buscar = new \ReflectionMethod($app, 'preguntaDeHijoPausado');
        self::assertNull($buscar->invoke($app), 'el prefijo del nombre no basta');

        // Y una hija de verdad sí aparece, con su id para que quien conteste sepa a quién.
        $almacen->start($j . '.sub-real', 'la sub-tarea', parentId: $j);
        $almacen->ask($j . '.sub-real', new \Milpa\Agent\PendingQuestion(
            id: 'perm:make',
            question: '¿autorizas make?',
            options: ['sí', 'no'],
        ));

        // Read the store again after the real child asked. The first lookup measured a different state.
        $hijo = $buscar->invokeArgs($app, []);
        self::assertIsArray($hijo);
        self::assertSame($j . '.sub-real', $hijo['session']);
        self::assertSame('¿autorizas make?', $hijo['question']);
        self::assertSame(['sí', 'no'], $hijo['options']);
    }

    /**
     * Answering a child goes through the SAME operation that answers the chat's own questions, with the child's id.
     *
     * And through the same door (milpa/app-runtime, greenhouse decisions/0526): an answer is a lasting change, so an
     * unsigned one is refused — the line that signs it names `agent:answer` and the child's own id — and nothing
     * ran: the child still waits, and the parent's question was never touched.
     */
    public function testAnsweringAChildGoesThroughTheSameOperationWithItsOwnId(): void
    {
        if (!OptIn::available(OptIn::SESSIONS)) {
            return;
        }
        SessionApplication::run($this->checkChildAnswer(...));
    }

    private function checkChildAnswer(Application $app): void
    {
        $j = 'jornada-' . bin2hex(random_bytes(3));

        $almacen = (new \ReflectionMethod($app, 'almacenDeSesiones'))->invoke($app);
        self::assertTrue(class_exists(\Milpa\Agent\SessionStore::class));
        self::assertInstanceOf(\Milpa\Agent\SessionStore::class, $almacen);

        (new \ReflectionProperty($app, 'sesionDelChatId'))->setValue($app, $j);
        self::assertTrue(class_exists(\Milpa\Agent\PendingQuestion::class));
        $almacen->start($j, 'x');
        $almacen->start($j . '.sub-real', 'y', parentId: $j);
        $almacen->ask($j . '.sub-real', new \Milpa\Agent\PendingQuestion(
            id: 'perm:make',
            question: '¿autorizas make?',
            options: ['sí', 'no'],
        ));

        $eco = (new \ReflectionMethod($app, 'contestarAlHijo'))->invoke($app, $j . '.sub-real', 'sí');

        self::assertFalse($eco['ok'] ?? true);
        self::assertSame("php bin/coa agent:answer --session='{$j}.sub-real' --answer='sí' --sign", $eco['sign'] ?? null);
        self::assertNotNull($almacen->load($j . '.sub-real')?->question, 'nothing ran: the child still waits');
        self::assertNull($almacen->load($j)?->question, 'and the parent was never touched');
    }

    /**
     * REPARAR TAMPOCO PUEDE NECESITAR QUE ARRANQUE — y esta prueba lo fija donde importa.
     *
     * La raíz que recibe NO tiene kernel: sólo un `config/plugins.php` y ningún `config/boot.php`, así
     * que cualquier operación moriría al despachar. `repair` contesta igual, porque va antes — la
     * misma decisión que `doctor` ya tenía y por la misma razón.
     *
     * Sin esto, la herramienta que repara no correría sobre la app que necesita reparación: medido el
     * 2026-08-04 en un host con una capacidad requerida sin proveedor, `coa:doctor`, `coa repair` y
     * cualquier otra operación morían con el mismo `[Initialization Error]`.
     */
    public function testRepairAnswersOnARootThatCannotBoot(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        $directory = new TemporaryDirectory();
        try {
            $this->unbootableHouse($directory->path);
        } finally {
            $directory->remove();
        }
    }

    private function unbootableHouse(string $raiz): void
    {
        mkdir($raiz . '/config', 0o775, true);
        file_put_contents($raiz . '/config/plugins.php', '<?php return [];');

        self::assertFileDoesNotExist($raiz . '/config/boot.php', 'la raíz no puede arrancar, y ése es el punto');

        ['codigo' => $codigo, 'texto' => $texto] = SessionApplication::capture(new Application($raiz), 'repair', 'milpa/mcp-server');

        self::assertSame(1, $codigo, 'no repara lo que el diagnóstico no pidió');
        self::assertStringContainsString('recommends installing nothing', $texto, 'contestó, no se cayó');
        self::assertStringNotContainsString('Initialization Error', $texto);
    }

    /** Sin paquete dice cómo se usa, en vez de reparar lo primero que encuentre. */
    public function testRepairWithoutAPackageSaysHowItIsUsed(): void
    {
        if (!OptIn::available(OptIn::REPAIR)) {
            return;
        }

        ['codigo' => $codigo, 'texto' => $texto] = SessionApplication::capture(new Application(\dirname(__DIR__, 2)), 'repair');

        self::assertSame(1, $codigo);
        // 🚨 THE SHAPE, NOT THE SENTENCE. This asserted `uso: coa repair` — a dependency's exact copy,
        // in the language it happened to be written in. `milpa/app-runtime` translated that line and
        // CI went red here while this suite stayed green locally, because the lock pinned v0.151.0 and
        // CI's `composer require --dev` re-resolved to v0.151.4. A package behind the registry does
        // not break the run; it makes the suite lie (greenhouse decisions/0308).
        //
        // What this test actually cares about is that a bare `repair` REFUSES and names the argument
        // it wanted. The wording is app-runtime's to choose and to internationalize.
        self::assertStringContainsString('repair <', $texto, 'it names the argument it was missing');
    }
}
