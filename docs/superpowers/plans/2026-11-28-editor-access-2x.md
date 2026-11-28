# Redacteurtoegang 2.6.0 (Neos 9, branch `main`): bouwplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Redacteurtoegang met precies dezelfde functies als 1.4.0 (Neos 8) beschikbaar maken voor Neos 9.0–9.2. Daar komt de Neos 9-tool `neos_sync_workspace` bij.

**Architecture:** De code onder `Classes/EditorAccess/` uit 1.x gaat **ongewijzigd** mee: OAuth, tokencontrole, MCP-endpoint, tools, module en checker. Per lijn verschilt alleen de servicelaag die die code aanroept: `UpAssist\Neos\Mcp\Service\…`. Op `main` wordt die servicelaag gebouwd op de content repository van Neos 9, met **dezelfde publieke signatures** als op 1.x. Een contracttest bewaakt die gelijkheid, en een CI-job bewaakt dat `Classes/EditorAccess/` in beide branches identiek blijft.

**Tech Stack:** PHP 8.2+, Neos/Flow 9.0–9.2, Neos 9 ContentRepository (commands/subgraphs, `WorkspaceService`, `ContentRepositoryAuthorizationService`), `mcp/sdk` 0.10.*, `league/oauth2-server` ^8.5, Doctrine (ORM 2.20 / DBAL 3 in de dev-install), PHPUnit via de Flow BuildEssentials.

**Spec:** `docs/superpowers/specs/2026-11-26-editor-access-design.md` (op `main`)
**Voorganger:** `docs/superpowers/plans/2026-11-26-editor-access-1x.md`. De branch `feature/editor-access-1x` in `/Volumes/Projects/_packages/neos-mcp--1.x` is volledig gereviewd. De ledger (`.superpowers/sdd/2026-11-26-editor-access-1x/progress.md` in die worktree) bevat alle rulings, en de taakrapporten daar bevatten de exacte signatures.

## Global Constraints

- Werk in `/Volumes/Projects/_packages/neos-mcp` (de checkout van `main`). Maak een nieuwe branch `feature/editor-access-2x` vanaf `main`. De dev-installs `neos9-dev` (9.2.0), `neos90-dev` (9.0.17) en `neos91-dev` (9.1.10) in `/Volumes/Projects/_tools/` verwijzen met een symlink naar deze checkout, dus wissel daar nooit van branch zonder dat te melden.
- Taak 1 werkt op 1.x, in `/Volumes/Projects/_packages/neos-mcp--1.x`, op branch `feature/editor-access-1x`. Na taak 1 verandert er niets meer aan 1.x, behalve identieke wijzigingen aan gedeelde bestanden (zie hieronder).
- **Gedeelde bestanden zijn byte-identiek in beide branches:** `Classes/EditorAccess/**`, `Resources/Private/Templates/EditorAccess/**`, `Resources/Private/Layouts/EditorAccess*`, `Resources/Private/Translations/*/EditorAccess.xlf`, en de tests onder `Tests/Unit/EditorAccess/**`. Moet een van die bestanden voor Neos 9 anders, dan pas je het zo aan dat het op beide lijnen werkt, en commit je dezelfde wijziging ook op `feature/editor-access-1x`. Beide test-suites draaien daarna opnieuw.
- **Per lijn verschillend:** `Classes/Service/**`, `Classes/Controller/**` (REST), migraties, `Tests/Functional/**` (behalve waar ze letterlijk overeenkomen), en NodeTypes/Settings voor Testing.
- `composer.json` op main: `"mcp/sdk": "0.10.*"`, `"league/oauth2-server": "^8.5"`, `"ext-curl": "*"`, `"ext-openssl": "*"`. `neos/neos` en `neos/flow` blijven `^9.0`, PHP blijft 8.2+.
- Alle waarden, teksten, scopes, TTL's, de naamgeving van de AI-workspace, de redirect-allowlist, de headers en de foutcodes zijn gelijk aan 1.x. De bron is de code op `feature/editor-access-1x`, niet de spec, want 1.x heeft ze na de reviews aangescherpt.
- Ontwikkelaarstoegang op main verandert niet: REST, `ApiTokenProvider`, `X-MCP-Token` en de gedeelde `mcp`-workspace met de rolverdeling van nu. Taak 3 legt dat vast.
- Nergens `withoutAuthorizationChecks` in code van redacteurtoegang. Ook de servicelaag gebruikt voor redacteurtoegang altijd een content repository waarbij de security context van de ingelogde redacteur geldt.
- Tests draaien vanuit `/Volumes/Projects/_tools/neos9-dev`, met eerst `source ~/.zshrc`. Controleer altijd eerst met `pgrep -fl phpunit` dat er geen andere testrun loopt, en draai nooit twee suites tegelijk.
  - unit: `bin/phpunit -c Build/BuildEssentials/PhpUnit/UnitTests.xml Packages/Application/UpAssist.Neos.Mcp/Tests/Unit`
  - functioneel: `FLOW_CONTEXT=Testing bin/phpunit -c Build/BuildEssentials/PhpUnit/FunctionalTests.xml Packages/Application/UpAssist.Neos.Mcp/Tests/Functional`
- Commits zonder `Co-Authored-By`. Pushen en taggen gebeurt pas na een akkoord van Henjo. 1.4.0 en 2.6.0 worden **samen** uitgebracht. Dat valt buiten dit plan.

## Review Focus

1. **`neos_sync_workspace` met `force` zonder expliciet verzoek, of zonder te noemen wat verloren gaat.** Verwacht: een gewone rebase. Bij een conflict noemt de tool de nodes en verandert er niets. Force kan alleen met `force: true`, en de toolbeschrijving zegt wanneer. Test in taak 9.
2. **De AI-workspace krijgt per ongeluk een groepsrol.** De dev-`mcp`-workspace geeft `Neos.Neos:Editor` de rol COLLABORATOR, en dat patroon mag niet mee. Verwacht: alleen de eigenaar heeft rechten, een andere redacteur kan niet lezen, een admin alleen *manage*. Test in taak 6.
3. **Halve wijzigingen in Neos 9.** Commands worden per command vastgelegd, zonder unit of work. Een tool die meerdere commands nodig heeft, zoals een create plus references of properties, mag na een fout geen halve node achterlaten. Verwacht: eerst alles valideren, en pas daarna het eerste command. Test in taak 8.
4. **Node-privileges van Neos 9 (subtree tags, `EditNodePrivilege`) worden niet afgedwongen,** omdat de servicelaag een CR-instantie of een helper gebruikt zonder AuthProvider. Verwacht: een redacteur zonder schrijfrecht op een subtree krijgt `isError` en er verandert niets. Test in taak 8.
5. **`Classes/EditorAccess/` gaat uit elkaar lopen tussen de branches.** Verwacht: de CI-job faalt bij elk verschil, en de contracttest faalt als een service-signature afwijkt. Test in taak 11 en taak 1.

---

### Task 1 (1.x): EditorAccess Neos-onafhankelijk maken en het contract vastleggen

**Files (in `/Volumes/Projects/_packages/neos-mcp--1.x`):**
- Create: `Classes/EditorAccess/Mcp/WriteRollback.php` (interface), `Classes/Service/Content/Neos8WriteRollback.php`, `Tests/Fixtures/service-contract.json`, `Tests/Unit/ServiceContractTest.php`
- Modify: `Classes/EditorAccess/Mcp/Tool/AbstractTool.php` (geen `ContextFactoryInterface` meer), `Classes/Service/AiWorkspaceService.php` (plus `ensureNameFor`), `Classes/Service/Content/PublishService.php` (plus `supportsSync`/`syncWorkspace`), `Configuration/Objects.yaml`, de tools die `->getName()` op een workspace-object aanroepen.

**Interfaces:**
- Produces:
  - `interface WriteRollback { public function discardPendingChanges(): void; }`. Op 1.x zit hier het huidige `clearState()` + `contextFactory->reset()` in, op main een no-op of compensatie (taak 8). Gebonden via `Objects.yaml`.
  - `AiWorkspaceService::ensureNameFor(User $user): string`. Alle code onder EditorAccess gebruikt alleen deze methode, `workspaceNameFor` en `workspaceTitleFor`, en raakt nooit een `Workspace`-object aan.
  - `PublishService::supportsSync(): bool` (op 1.x `false`) en `PublishService::syncWorkspace(string $workspaceName, bool $force): array` (op 1.x een `BridgeException(501)`).
  - `Tests/Fixtures/service-contract.json` legt per klasse uit `UpAssist\Neos\Mcp\Service\…` die EditorAccess gebruikt de publieke methoden vast, met parameternamen, types, defaults en returntype. Het gaat om `AiWorkspaceService`, `BridgeException`, `InvalidDimensionsException`, `EntityCrudService`, `Content\ContentReadService`, `Content\ContentWriteService`, `Content\AssetService`, `Content\PublishService`, `Content\UploadSource` en `Content\NodeLocator` (alleen de methoden die EditorAccess aanroept). Je genereert het bestand met een klein script in `Build/` en `ServiceContractTest` controleert het met reflection.
- Controleer met `grep -rn 'use Neos\\ContentRepository\\Domain\|use Neos\\Neos\\Domain\\Service\|ContextFactory' Classes/EditorAccess` dat de uitkomst leeg is. Toegestaan zijn alleen Neos-klassen die in Neos 8 én 9 bestaan: `Neos\Neos\Domain\Model\User`, `Site`, `SiteRepository`, `AbstractModuleController` en de Flow-klassen.

- [ ] **Step 1:** Schrijf `ServiceContractTest::testServicesMatchContract` en draai hem. Hij faalt, want de fixture bestaat nog niet. Genereer de fixture, draai opnieuw: PASS.
- [ ] **Step 2:** Vervang in AbstractTool het opruimen via `ContextFactoryInterface` door `WriteRollback`. Laat de tools `ensureNameFor` gebruiken. Voeg `supportsSync`/`syncWorkspace` toe.
- [ ] **Step 3:** Draai beide suites op neos8-dev en op neos83-dev, één tegelijk: PASS. `failedToolLeavesNoHalfWrittenChanges` moet blijven slagen.
- [ ] **Step 4: Commit** `refactor(editor-access): line-agnostic EditorAccess, service contract`.

### Task 2 (main): Branch, afhankelijkheden, gedeelde code en OAuth zonder CR

**Files (in `/Volumes/Projects/_packages/neos-mcp`, branch `feature/editor-access-2x`):**
- Commit eerst de bestaande, nog ongecommitte `docs/superpowers/specs/…` en `docs/superpowers/plans/…` (beide plannen), als `docs: editor access design and plans`.
- Copy van 1.x (na taak 1): `Classes/EditorAccess/**`, de gedeelde Resources, `Tests/Unit/EditorAccess/**`, `Tests/Fixtures/Keys/*`, `Tests/Fixtures/service-contract.json`, `Tests/Unit/ServiceContractTest.php`.
- Modify: `composer.json`, `Configuration/{Settings,Policy,Routes,Caches,Objects,Views}.yaml` (de editorAccess-delen uit 1.x overnemen, de dev-delen van main laten staan), `Configuration/Testing/Settings.yaml` (editorAccess aan, `resourceUrl: 'https://neos.test/neos/mcp/server'`, inline PEM), `Classes/Command/McpCommandController.php` (bestaat al op main: `generateKeys` en `checkEditorAccess` toevoegen).
- Create: `Migrations/Mysql/…` en `Migrations/Postgresql/…` voor de drie tabellen `upassist_neos_mcp_*`, inclusief de indexen en kolommen uit 1.x (`grantedat` en de index op refreshtoken.accesstokenid). Je mag één migratie per platform maken met het eindschema van 1.x. Zet platform-guards voor DBAL 3 en 4 (MySQL, MariaDB en PostgreSQL).
- Create (tijdelijk): stubs van de servicelaag die aan het contract voldoen en `BridgeException(501)` gooien. De echte implementaties volgen in taak 4–7.

- [ ] **Step 1:** Draai na het kopiëren `ServiceContractTest`. Hij faalt tot de stubs er zijn, en slaagt daarna.
- [ ] **Step 2:** Draai de unit-tests onder `Tests/Unit/EditorAccess`: PASS, met dezelfde bestanden als op 1.x.
- [ ] **Step 3:** Port de functionele tests die geen content repository nodig hebben: OAuth (authorize, token, keys, CIMD, HTTP-client), Security, MCP-endpoint (alleen initialize en tools/list), Diagnostics en UnusableKeys. Pas Neos 9-verschillen aan in de test-helpers (gebruikers en accounts aanmaken), niet in de assertions. Draai ze: PASS.
- [ ] **Step 4:** `./flow doctrine:migrate` op neos9-dev, daarna `./flow doctrine:validate`. Er mag geen verschil zijn voor `upassist_neos_mcp_*`.
- [ ] **Step 5:** Zet een kopie van de 1.x-tree naast main en controleer dat `diff -r` over de gedeelde paden leeg is.
- [ ] **Step 6: Commit** `feat(editor-access): shared editor access code and OAuth on Neos 9`.

**Ruling vooraf:** dwingt Neos 9 of Flow 9 een wijziging in een gedeeld bestand af (bijvoorbeeld een andere signature van `callActionMethod`, een andere naam van een module-privilege of een andere backend-layout), dan geldt de regel uit de Global Constraints: één versie die op beide lijnen werkt, ook committen op 1.x en daar opnieuw testen.

### Task 3 (main): Testinfrastructuur voor de content repository en vastleggen van het REST-gedrag

**Files:**
- Create: `Tests/Functional/Support/ContentRepositoryTestCase.php` (basisklasse), `Tests/Functional/Rest/RestCharacterizationTest.php`, `Tests/Functional/Rest/Snapshots/*.json`
- Modify: `Configuration/Testing/NodeTypes.yaml` en `Settings.yaml` (de testsite en de content dimensions)

**Interfaces:**
- Produces: `ContentRepositoryTestCase` zet per testklasse een eigen CR op met een testsite, twee sites, twee dimensies en een paar pagina's met content. Tussen tests ruimt hij die op. De Neos 9-CR draait niet op SQLite, dus de Testing-context gebruikt **MySQL/MariaDB**: de database `flow_functional_testing` op de dev-databaseserver van neos9-dev, met `driver: pdo_mysql` in de Testing-settings van de dev-install. Zet dat in de README, en controleer of die database alleen testdata bevat.
- `RestCharacterizationTest` werkt zoals op 1.x, met dezelfde aanpak en dezelfde normalisatie (`<id>`, `<date>`, `<token>`, alleen op bekende keys), en decodeert zonder assoc. Hij dekt elke publieke action van `McpBridgeController` en `EntityCrudController` met `site=`, `dimensions=` (ook als JSON-string), foutpaden en follow-up-reads na wijzigingen. De parameternamen op main zijn bijvoorbeeld `nodeAggregateId` in plaats van `contextPath`.

- [ ] **Step 1:** Bouw de basisklasse. Een rooktest bewijst dat een CR met site, pagina en tweede dimensie opgezet en weer opgeruimd wordt binnen 30 s. Lukt een MySQL-testdatabase niet, stop dan met status `BLOCKED` en leg uit waarom. Val in dat geval terug op de scenario-scripts in `Tests/Scenarios/` tegen een draaiende server, en meld dat.
- [ ] **Step 2:** Draai de karakterisering twee keer: run 1 schrijft de snapshots en faalt, run 2 slaagt.
- [ ] **Step 3: Commit** `test: Neos 9 content repository test base and REST characterization`.

### Task 4 (main): Leesoperaties naar `ContentReadService` volgens het contract

**Files:**
- Create: `Classes/Service/Content/ContentReadService.php`, `Classes/Service/Content/NodeLocator.php`, `Classes/Service/Content/NodeSerializer.php` (alleen als de controller-logica zich zo laat verdelen), `Classes/Service/BridgeException.php`
- Modify: `Classes/Controller/McpBridgeController.php` (de lees-actions worden wrappers), en `ContentRepositoryService` waar dat nodig is.

**Interfaces:**
- Consumes: het contract uit taak 1 en de bestaande `ContentRepositoryService`.
- Produces: `ContentReadService` met exact de signatures uit `service-contract.json`. De parameter die op 1.x `contextPath` heet, neemt een node-referentie aan: een node aggregate id, of een Neos 8-contextpad waarvan het deel `@…` genegeerd wordt. Dezelfde naam en hetzelfde type als op 1.x, zodat de tools ongewijzigd blijven werken.
- **Statefulness:** `ContentRepositoryService::selectSite` en `selectDimensions` houden toestand vast. Elke servicemethode zet site en dimensies zelf, en zet ze bij `null` terug. Niets mag leunen op toestand uit een vorige aanroep. Zelfde ruling als op 1.x.

- [ ] **Step 1:** Schrijf `ContentReadServiceTest::testGetPageContentReadsGivenWorkspace` en `testSiteSelectionDoesNotLeakBetweenCalls`. Ze falen.
- [ ] **Step 2:** Verplaats de logica en laat `BridgeException` met dezelfde status en melding op dezelfde manier terugkomen als de REST-respons nu.
- [ ] **Step 3:** Draai de servicetests en de karakterisering: PASS, en de snapshots zijn ongewijzigd.
- [ ] **Step 4: Commit** `refactor: move read operations into ContentReadService`.

### Task 5 (main): Schrijfoperaties, assets en publiceren naar services volgens het contract

**Files:**
- Create: `Classes/Service/Content/{ContentWriteService,AssetService,PublishService,UploadSource}.php`
- Modify: `Classes/Controller/McpBridgeController.php`

**Interfaces:**
- Produces: de signatures uit het contract. `UploadSource` heeft `fromLocalPath`, `fromUrl` en `fromBase64`. Ze mogen dezelfde implementatie hebben als op 1.x, omdat ze niet van de Neos-versie afhangen: kopieer ze en zet ze in het contract.
- Het review-status-signaal `nodeMutated` verhuist mee naar `ContentWriteService` (zoals op 1.x), met een aanpassing in `Package.php` en een regel in de CHANGELOG.
- `PublishService::publish` publiceert alleen de opgegeven workspace naar zijn base, zoals de bestaande `publishWorkspace` en `publishRequestedDimensions`. `supportsSync()` geeft `true`. `syncWorkspace` komt in taak 9.

- [ ] **Step 1:** Schrijf `ContentWriteServiceTest::testUpdateWritesOnlyGivenWorkspace` en `PublishServiceTest::testPublishesOnlyGivenWorkspace`. Ze falen.
- [ ] **Step 2:** Verplaats de logica naar de services.
- [ ] **Step 3:** Draai alle functionele tests en de karakterisering: PASS, en de snapshots zijn ongewijzigd. Draai daarnaast `Tests/Scenarios/dimensions.sh` als de dimensies van de dev-install dat toelaten. Gaat dat niet, meld het dan.
- [ ] **Step 4: Commit** `refactor: move write, asset and publish operations into services`.

### Task 6 (main): AI-workspace per gebruiker op Neos 9

**Files:**
- Create: `Classes/Service/AiWorkspaceService.php` (Neos 9), `Tests/Functional/Service/AiWorkspaceServiceTest.php`

**Interfaces:**
- Produces: dezelfde publieke methoden als op 1.x: `workspaceNameFor`, `workspaceTitleFor`, `ensureNameFor`, en `ensureFor` als het contract die bevat. De naam is `'mcp-' . substr(hash('sha256', $userId), 0, 24)`, met dezelfde user-UUID als op Neos 8 (`UserId` is de persistence identifier van de User). Hij is altijd ≤ 36 tekens in `[a-z0-9-]`.
- Aanmaken met `WorkspaceService::createSharedWorkspace(crId, name, title, description, baseWorkspaceName: live)` en `assignWorkspaceRole(crId, name, WorkspaceRoleAssignment::createForUser($userId, WorkspaceRole::MANAGER))`. **Geen enkele groepsrol.** Gebruik `createPersonalWorkspace` niet, want Neos 9 staat één persoonlijke workspace per gebruiker toe. Controleer met de bron van 9.0 en 9.2 of de eigenaar zo alle rechten heeft (via de metadata van de workspace-eigenaar of de MANAGER-rol) en of een admin alleen *manage* krijgt (`ContentRepositoryAuthorizationService::getWorkspacePermissions`).
- Bestaat de naam al, maar met andere rollen of een andere base: `BridgeException(409)`, en de workspace niet overnemen.

- [ ] **Step 1:** Schrijf deze tests (ze falen):
  - `testCreatesWorkspaceOnFirstCall`
  - `testIdempotent`
  - `testRecreatedAfterDeletion`
  - `testOtherEditorCannotRead` (`getWorkspacePermissions` als een andere redacteur geeft `read=false`)
  - `testAdministratorCanManageButNotRead`
  - `testNoGroupRoleAssigned` (Review Focus 2)
  - `testNameIsStableWhenUserIsRenamed`
  - `testRefusesForeignWorkspaceOfThatName`
- [ ] **Step 2:** Implementeer.
- [ ] **Step 3:** Draai de tests: PASS.
- [ ] **Step 4: Commit** `feat(editor-access): private AI workspace per user on Neos 9`.

### Task 7 (main): EditorAccess-endpoint en tools op Neos 9 aan de praat

**Files:**
- Remove: de stubs uit taak 2.
- Port (letterlijk waar het kan): de functionele tests onder `Tests/Functional/EditorAccess/Mcp/*` (endpoint, ToolParity, ToolBehaviour), het module-test en de AiWorkspace-tests, met fixtures die op `ContentRepositoryTestCase` draaien.

**Interfaces:**
- Consumes: de services uit taak 4 en 5, en `AiWorkspaceService` uit taak 6.
- `ToolParityTest` gebruikt dezelfde `Tests/Fixtures/client-tools.json` als 1.x. De lijst met toolnamen is die van 1.x, plus `neos_sync_workspace` (taak 9).

- [ ] **Step 1:** Draai de geporte tests: ze falen waar Neos 9-gedrag nog ontbreekt.
- [ ] **Step 2:** Los dat op in de servicelaag. Raak `Classes/EditorAccess` niet aan, of volg de regel voor gedeelde bestanden.
- [ ] **Step 3:** Draai beide suites: PASS.
- [ ] **Step 4: Commit** `feat(editor-access): MCP tools on Neos 9`.

### Task 8 (main): Rechten van Neos 9 en geen halve wijzigingen

**Files:**
- Create: `Classes/Service/Content/Neos9WriteRollback.php` (via `Objects.yaml` aan `WriteRollback` gebonden)
- Modify: `ContentWriteService` (valideren vóór het eerste command)
- Test: `Tests/Functional/EditorAccess/Mcp/Neos9PrivilegeTest.php`, `Tests/Functional/Service/ContentWriteServiceAtomicityTest.php`

**Interfaces:**
- Produces: `ContentWriteService` valideert alle invoer voordat het eerste command uitgaat: property-waarden, reference-doelen, toegestane node types, dimensies en de parent. Daarna stuurt hij de commands. `Neos9WriteRollback::discardPendingChanges()` ruimt alleen nog Flow-persistence op, zoals assets, want CR-commands zijn dan al vastgelegd. Eén operatie mag nooit een deel van haar commands vastleggen en daarna een validatiefout geven.

- [ ] **Step 1:** Schrijf deze tests (ze falen):
  - `testCreateWithInvalidReferenceLeavesNoNode` (Review Focus 3)
  - `testCreateWithInvalidPropertyLeavesNoNode`
  - `testMissingEditPrivilegeReturnsToolErrorAndChangesNothing`: een subtree met een `EditNodePrivilege` dat de redacteur niet heeft (Review Focus 4)
  - `testServiceUsesAuthorizedContentRepository`: `ContentRepositoryRegistry` levert de CR met AuthProvider, en er staat nergens `withoutAuthorizationChecks` in `Classes/`
- [ ] **Step 2:** Implementeer.
- [ ] **Step 3:** Draai de tests: PASS.
- [ ] **Step 4: Commit** `fix(editor-access): validate before commands, enforce Neos 9 privileges`.

### Task 9: `neos_sync_workspace` (gedeelde tool, alleen geregistreerd als `supportsSync()`)

**Files:**
- Create (gedeeld, dus op beide branches): `Classes/EditorAccess/Mcp/Tool/SyncWorkspaceTool.php`
- Modify (gedeeld): `Classes/EditorAccess/Mcp/ToolRegistry.php` (registreert de tool alleen als `PublishService::supportsSync()`)
- Modify (main): `Classes/Service/Content/PublishService.php` (`syncWorkspace`), `PublishService::publish` (meldt conflicten)
- Test (main): `Tests/Functional/EditorAccess/Mcp/SyncWorkspaceTest.php`. Op 1.x: een test dat de tool er niet is.

**Interfaces:**
- Produces:
  - Tool `neos_sync_workspace` met scope `neos:write` en invoer `{force?: boolean}`.
  - Beschrijving, in het Engels, zoals de andere toolbeschrijvingen: "Rebase the AI workspace onto its base. Without force a conflict changes nothing and lists the conflicting nodes. Use force only when the user explicitly asks for it, after naming the changes that will be lost."
  - `PublishService::syncWorkspace(string $workspaceName, bool $force): array` geeft `{status: 'up-to-date'|'rebased'|'conflicts', conflicts: [{nodeAggregateId, label, reason}]}`. Bij een conflict zonder force wordt niets gewijzigd. Met force wordt de rebase strategie FORCE gebruikt, en het resultaat noemt de weggegooide wijzigingen.
  - Faalt `neos_publish_changes` doordat de workspace achterloopt of conflicten heeft, dan volgt `BridgeException(409)` met een melding die naar `neos_sync_workspace` verwijst.
  - De instructies en de beschrijving van publish noemen sync alleen als `supportsSync()` waar is. Dat is een conditionele zin in de gedeelde code.

- [ ] **Step 1:** Schrijf deze tests (ze falen):
  - `testUpToDate`
  - `testRebaseWithoutConflicts`
  - `testConflictWithoutForceChangesNothingAndListsNodes`
  - `testForceDiscardsAndReportsLostChanges`
  - `testPublishOutdatedSuggestsSync`
  - `testSyncRequiresWriteScope`
  - op 1.x: `testSyncToolNotOfferedOnNeos8`
- [ ] **Step 2:** Implementeer. Commit de gedeelde bestanden identiek op beide branches.
- [ ] **Step 3:** Draai beide lijnen: PASS. Controleer de toolnamenlijst op main: 1.x plus `neos_sync_workspace`.
- [ ] **Step 4: Commit** (beide branches) `feat(editor-access): neos_sync_workspace for Neos 9`.

### Task 10: Review-uitleg in de Neos 9-UI en de module

**Files:**
- Modify (gedeeld, zo nodig): `Resources/Private/Translations/*/EditorAccess.xlf`, `AbstractTool::WRITES_AI_WORKSPACE`, de workflowinstructies van `GetSiteContextTool`
- Test: de tests die deze teksten controleren, op beide lijnen.

- [ ] **Step 1:** Controleer in Neos 9.0, 9.1 en 9.2 (in de bron van `Neos.Workspace.Ui` en eventueel in de browser van neos9-dev) waar en onder welk label een eigenaar de wijzigingen van zijn gedeelde workspace bekijkt, publiceert en weggooit.
- [ ] **Step 2:** Is het pad gelijk aan dat van Neos 8 (Beheer → Werkruimten → "AI – naam" → Herziening), dan verandert er niets. Is het anders, maak dan één tekst die voor beide lijnen klopt, zoals "in de module Werkruimten bij 'AI – <naam>'". Pas die tekst op beide branches toe en werk de tests bij.
- [ ] **Step 3:** Controleer dat de backendmodule op Neos 9 rendert: de geporte module-test is groen.
- [ ] **Step 4: Commit** (beide branches, als er iets veranderd is) `docs(editor-access): review guidance for Neos 8 and 9`.

### Task 11: CI-pariteit, documentatie en verificatie op 9.0, 9.1 en 9.2

**Files:**
- Create (beide branches): `.github/workflows/editor-access-parity.yml`. Die haalt de andere branch op (`git fetch origin 1.x` of `main`) en draait `diff -r` over de gedeelde paden uit de Global Constraints, met een expliciete uitzonderingslijst in het workflow-bestand. Bij een verschil faalt hij.
- Modify: `README.md` (main: de tabel "Which access do you need?", de sectie "Editor access" gelijk aan 1.x plus de Neos 9-verschillen: `neos_sync_workspace`, de MySQL-testdatabase, de compatibiliteitskolom), `CHANGELOG.md` ("Unreleased – Editor access", dezelfde tekst als 1.x plus de Neos 9-regels)

- [ ] **Step 1:** Draai de parity-job lokaal als script: geen verschil. Wijzig daarna bewust één byte in een gedeeld bestand: de job faalt. Zet het terug.
- [ ] **Step 2:** Draai de volledige unit- en functionele suites achter elkaar op `neos90-dev`, `neos91-dev` en `neos9-dev`, telkens met eerst `doctrine:migrate` en `doctrine:validate`. Alles PASS. Draai daarna de suites van 1.x opnieuw op neos8-dev en neos83-dev: PASS.
- [ ] **Step 3:** Draai `./flow mcp:checkEditorAccess` op neos9-dev. Met redacteurtoegang uit moeten er nette FAIL-regels komen, zonder stacktrace.
- [ ] **Step 4: Commit** (beide branches waar van toepassing) `ci: editor access parity between main and 1.x` en `docs: editor access on Neos 9`.

---

## Na dit plan

- Herhaal de handmatige end-to-end-test, met dezelfde stappen als voor 1.x, op neos9-dev met Claude Code.
- Release: 1.4.0 en 2.6.0 samen taggen. Dat vraagt een akkoord van Henjo. Daarna `@upassist/neos-mcp` (de client) met de export-tools-branch mergen. Daarna de uitrol bij rwv.nl volgens spec §6.
