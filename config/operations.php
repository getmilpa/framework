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

/**
 * The capabilities this app adopts from PACKAGES, not from plugins.
 *
 * A plugin contributes its operations when it boots; a package does not boot, so what it publishes is
 * listed here. The difference is one of lifecycle, not mechanism, and that is why there are two lists.
 *
 * ── ONLY WHAT THIS APP SHIPS IS LISTED ──────────────────────────────────────────────────────────
 *
 * A capability you switch on declares its own provider here: `coa capabilities:enable milpa/devtools`
 * writes `DevToolsOperations` (`validate`, `make`, `doctor`) into this list, because the package names it
 * in its manifest. Pre-listing a class this app does not ship left a fresh app's static analysis red on
 * day one (greenhouse evidence/0565). If you `composer require` a capability by hand, add its provider
 * here by hand — or run `capabilities:enable`, which does both.
 *
 * ── A CLASS THAT IS NOT THERE IS SKIPPED, NEVER FATAL ───────────────────────────────────────────
 *
 * The dispatcher checks `class_exists()` before building each provider: an app-runtime older than a
 * provider listed here boots with fewer operations instead of not booting. It is the right degradation
 * for a declarative list — whoever wrote it stated an intention, and an intention that cannot be met yet
 * should not stop the app from starting.
 *
 * @return list<class-string<\Milpa\Command\CommandProvider>>
 */
return [
    // EL CATÁLOGO VA PRIMERO, y no está gateado por nada: es la única operación que una app tiny
    // siempre tiene. Si dependiera de un paquete, la app más pequeña —la que más necesita que le
    // enseñen el camino— sería justo la que no lo tendría (ADR-0040).
    Milpa\AppRuntime\Operations\CapabilityOperations::class,

    // THE CONSTITUTION SITS NEXT TO THE CATALOGUE, ungated for the same reason: the newborn —
    // the app that has not been founded yet — is exactly the one that needs the system to teach
    // it the rite. `foundation` reads (and teaches when there is nothing); `foundation:found`
    // writes the constitution and its acta, once (greenhouse decisions/0004).
    //
    // On an app-runtime older than the group, `class_exists()` above skips it and the app keeps
    // booting — the documented degradation of this list, exercised on purpose.
    // WHAT THIS HOUSE WAS BORN FROM, AND WHAT A NEWER SKELETON WOULD DO TO IT. `framework:provenance`
    // and `framework:diff` read; `framework:apply` writes the files this app boots from, declares
    // itself Privileged over something Executable, and carries a scope — so no host can expose it over
    // HTTP without a policy to judge the caller (greenhouse decisions/0295).
    //
    // Declared here, in the app, because these operations only make sense for a house created FROM this
    // skeleton — which is exactly what `.milpa/framework.json` records.
    Milpa\AppRuntime\Operations\FrameworkOperations::class,
    Milpa\AppRuntime\Operations\FoundationOperations::class,

    // El agente de esta app: `coa agent "..."`. Ve las mismas operaciones que un cliente MCP, y sin
    // API key configurada dice qué falta en vez de fingir una respuesta.
    Milpa\AppRuntime\Operations\AgentOperations::class,

    // El otro lado de la pausa: `agent:sessions`, `agent:show` y `agent:answer`. Van aparte de
    // `AgentOperations` porque una sesión se pausa en un proceso y se contesta en otro — a veces desde
    // otra superficie, a veces al día siguiente.
    Milpa\AppRuntime\Operations\SessionOperations::class,

    // Los tokens con que alguien se identifica ante esta app por HTTP. Sólo terminal: quien puede
    // acuñar un token puede acuñar uno con todos los scopes.
    Milpa\AppRuntime\Operations\TokenOperations::class,

    // LA CONFIGURACIÓN DEL AGENTE, por el camino gobernado en vez de a mano (greenhouse
    // decisions/0027, evidence/0145). `config` lee lo que esta app corre y dice qué llaves declaran
    // DOS archivos a la vez; `config:set` escribe una llave sin que nadie tenga que saber dónde vive
    // ni cómo se anida — la misma razón por la que `make` andamia un controller.
    //
    // WRITING CARRIES A BORROWED CEILING: the heaviest thing the edited criterion can permit, because
    // whoever edits the judge does not weigh less than what the judge governs. Built from this list
    // it receives no catalogue, so it borrows from an empty one — GOV-05 makes that the maximum of
    // every axis — and asks for consent rather than skipping it, the right side to err on. The real
    // catalogue is handed over in a second pass, once this list is complete.
    //
    // THE ORDER OF THESE LINES DOES NOT DECIDE A CEILING (greenhouse decisions/0224). Two providers
    // here borrow from each other — `config:set` folds the catalogue, `sequence:run` folds its
    // declared steps — and the loan is solved as a fixed point from their floors, the same one in
    // every order. Reordering this file changes how the catalogue is assembled and nothing else.
    Milpa\AppRuntime\Operations\ConfigOperations::class,

    // THE UI CATALOGUE — the agent asks what its own face is made of (greenhouse decisions/0214).
    // This house lets an agent WRITE a screen and, until this operation, gave it no way to ask which
    // components exist or what they are for: it composed blind over a library the house itself knows.
    //
    // It offers nothing at all when `milpa/live` is absent, which is why it sits ungated here: an app
    // without a UI gets an empty provider rather than a missing class, and an app that later installs
    // a component-declaring plugin gains its rows without touching this list.
    Milpa\AppRuntime\Operations\ComponentOperations::class,
    Milpa\AppRuntime\Operations\SequenceOperations::class,
    // THE ONLY DOOR BACK FROM A TRIAL (greenhouse decisions/0069, 0995). When a governed session
    // stages work — `make` runs in a trial workspace and answers «apply it with `sandbox:promote`» —
    // this provider is what offers that operation. Without it the scaffolder names a command this app
    // does not have, and an agent that did everything right stops on a debt it cannot pay: measured
    // three times (decisions/0227, 0331, evidence/0994), each time patched in a lab mount and never
    // here. In an app without milpa/agent it still boots and `sandbox:list` answers «no trials».
    Milpa\AppRuntime\Operations\TrialOperations::class,
    // A recipe ORIGINATES governed work (greenhouse decisions/0180, 0216): `recipe:apply` reads
    // recipes/<name>.json and drives its foundation, its capabilities and its scaffolds through the
    // same gate every operation passes. `recipe:list` names the ones this house ships and how to apply each.
    Milpa\AppRuntime\Operations\RecipeOperations::class,

    // WHAT BACKING SERVICES THE PLUGINS DECLARED, AND WHETHER THEY ANSWER (greenhouse decisions/0282).
    //
    // 🚨 IT IS HERE BECAUSE A FRESH APP COULD NOT SEE ITS OWN DECLARATION. `StackProviderInterface` has
    // shipped since decisions/0201 and the only reader lived inside `milpa/admin`, which is OPT-IN —
    // measured on cattle, a Mercure hub was running on the exact port a declared service names while
    // the app said the live hub was not connected and swallowed the sentence that says where to go.
    //
    // It READS. decisions/0201 («the runtime starts nothing») and decisions/0252 («starting containers
    // because somebody opened a page is authority a panel does not have») are decisions about the VERB,
    // and this operation has none. An app that declares no services gets an empty list, not an error.
    Milpa\AppRuntime\Operations\StackOperations::class,

    // Append-only architectural proposal channel ("Sin autoridad != sin voz", greenhouse decisions/0650):
    // agents voice friction via `proposal:raise` with zero authority escalation; humans adjudicate via `proposal:resolve`.
    Milpa\AppRuntime\Operations\ProposalOperations::class,

    // Governed writer for the `expose` opt-in list in `config/http.php` (greenhouse evidence/1321):
    // `http:expose` and `http:unexpose` require privileged authority, refuse wildcards and unguarded
    // operations before writing, and compose inside trial workspaces before promotion.
    Milpa\AppRuntime\Operations\HttpExposureOperations::class,
];
