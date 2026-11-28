# Redacteurtoegang 1.4.0 (Neos 8, branch `1.x`): bouwplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Redacteuren verbinden Claude met hun Neos 8-site via een remote MCP-connector. Ze loggen in met hun eigen Neos-account, en de AI werkt met hun eigen rechten in een privé AI-workspace.

**Architecture:** Er komt een nieuw MCP-endpoint `/neos/mcp/server` in de bridge-package, gebouwd op `mcp/sdk` (Streamable HTTP, resource server). Neos zelf wordt de OAuth 2.1 authorization server via `league/oauth2-server`, met de Neos-login als inlogscherm en CIMD voor clientregistratie. De logica van de REST-controller verhuist naar services, zodat REST (ontwikkelaarstoegang) en MCP-tools (redacteurtoegang) dezelfde code gebruiken.

**Tech Stack:** PHP 8.2+, Neos/Flow 8.3, `mcp/sdk` 0.10.*, `league/oauth2-server`, Doctrine ORM/migrations, Fluid (backendmodule), PHPUnit via de Flow BuildEssentials.

**Spec:** `docs/superpowers/specs/2026-11-26-editor-access-design.md` (op `main`)

**Vervolg:** plan 2, de port naar `main` (Neos 9, 2.6.0), wordt geschreven als dit plan is afgerond. De code onder `Classes/EditorAccess/` gaat dan ongewijzigd mee. Opnieuw gebouwd worden de services (taak 2–4), de AI-workspace (taak 11) en `neos_sync_workspace` (alleen Neos 9). De release van 1.4.0 en 2.6.0 gebeurt tegelijk, dus 1.4.0 wordt in dit plan **niet** getagd.

## Global Constraints

- Werk in de worktree `/Volumes/Projects/_packages/neos-mcp--1.x` (branch `1.x`). De dev-install `/Volumes/Projects/_tools/neos8-dev` heeft hem via een symlink onder `Packages/Application/UpAssist.Neos.Mcp`.
- `composer.json`: `"php": "^8.2"`, `"mcp/sdk": "0.10.*"`, `"league/oauth2-server": "^8.5"` (of nieuwer als dat in Flow 8 past, zie spec §8).
- Redacteurtoegang staat standaard uit: `UpAssist.Neos.Mcp.editorAccess.enabled: false`.
- Ontwikkelaarstoegang mag niet veranderen. REST-responses blijven byte-gelijk (taak 2 legt ze vast) en `ApiTokenProvider` en `X-MCP-Token` blijven zoals ze zijn.
- Alles wat Neos-onafhankelijk is, komt onder `Classes/EditorAccess/` (namespace `UpAssist\Neos\Mcp\EditorAccess\`). Alleen `Classes/EditorAccess/Mcp/` raakt `Mcp\*`-klassen van de SDK aan.
- De begrippen zijn letterlijk "Ontwikkelaarstoegang" / "Developer access" en "Redacteurtoegang" / "Editor access".
- Scopes: `neos:read`, `neos:write`, `neos:publish`.
- Toegestane redirect-URI's: `https://claude.ai/api/mcp/auth_callback`, plus loopback `http://localhost:<poort>/callback` en `http://127.0.0.1:<poort>/callback` met willekeurige poort. CIMD-hosts: standaard `claude.ai`.
- Access token 3600 s, refresh token 2592000 s, refresh-rotatie aan, PKCE alleen `S256`, `token_endpoint_auth_methods_supported: ["none"]`.
- Nergens `withoutAuthorizationChecks` in de code van redacteurtoegang.
- Naam van de AI-workspace: `'mcp-' . substr(hash('sha256', $userPersistenceIdentifier), 0, 24)`, titel `AI – <volledige naam>`, base `live`, eigenaar de gebruiker. Deze afleiding is ook in Neos 9 geldig (maximaal 36 tekens, `[a-z0-9-]`).
- Tests draaien vanuit `/Volumes/Projects/_tools/neos8-dev`:
  - unit: `bin/phpunit -c Build/BuildEssentials/PhpUnit/UnitTests.xml Packages/Application/UpAssist.Neos.Mcp/Tests/Unit`
  - functioneel: `FLOW_CONTEXT=Testing bin/phpunit -c Build/BuildEssentials/PhpUnit/FunctionalTests.xml Packages/Application/UpAssist.Neos.Mcp/Tests/Functional`
- Commits gaan in `1.x`, zonder `Co-Authored-By`. Pushen gebeurt pas na een akkoord van Henjo.

## Review Focus

1. **Een redacteur zonder de rol `UpAssist.Neos.Mcp:EditorAccess` doorloopt de login.** Verwacht: een nette pagina "Je hebt geen toegang tot de AI-assistent. Vraag je beheerder om toegang.", géén authorization code, en in Claude een `access_denied`. Test in taak 7.
2. **Redirect-URI's die op de allowlist lijken** (`http://localhost.evil.com:80/callback`, `http://user@127.0.0.1:5/callback`, `https://claude.ai.evil.com/api/mcp/auth_callback`, `https://claude.ai/api/mcp/auth_callback/../x`, `http://[::1]:5/callback`). Verwacht: allemaal geweigerd. Test in taak 5.
3. **Een token van een Neos-account dat sindsdien is gedeactiveerd, verwijderd of zijn rol kwijt is.** Verwacht: `401 invalid_token` bij de volgende tool-aanroep, ook al is de JWT nog geldig. Test in taak 9.
4. **Een tool-aanroep op een node waarvoor de redacteur een node-privilege mist.** Verwacht: een tool-fout met een begrijpelijke melding (`isError: true`), geen 500 en geen gedeeltelijke wijziging. Test in taak 12.
5. **Een server die de `Authorization`-header weghaalt.** Verwacht: `./flow mcp:checkEditorAccess` meldt precies dat, met de nginx- en Apache-regel erbij. Het endpoint zelf geeft dan een `401` met challenge, zodat Claude een loginlus laat zien in plaats van een onduidelijke fout. Test in taak 14.

---

### Task 1: Afhankelijkheden en configuratie

**Files:**
- Modify: `composer.json`, `Configuration/Settings.yaml`, `README.md` (alleen PHP-eis 8.1+ → 8.2+), `Configuration/Testing/Settings.yaml` (redacteurtoegang aan, `resourceUrl: 'https://neos.test/neos/mcp/server'`, sleutels uit `Tests/Fixtures/Keys/`)
- Create: `Tests/Fixtures/Keys/{private.key,public.key}` (alleen voor tests, gegenereerd met `openssl genrsa 2048`, private key `0600`)
- Create: `Classes/EditorAccess/EditorAccessConfiguration.php`, `Classes/EditorAccess/EditorAccessMisconfigured.php`
- Test: `Tests/Unit/EditorAccess/EditorAccessConfigurationTest.php`

**Interfaces:**
- Produces: `EditorAccessConfiguration::fromSettings(array $editorAccessSettings): self`, `isEnabled(): bool`, `assertComplete(): void` (gooit `EditorAccessMisconfigured` met `getMissingKeys(): array`), `resourceUrl(): string`, `issuer(): string` (scheme+host van `resourceUrl`, zonder pad en zonder slash aan het eind), `accessTokenTtl(): int`, `refreshTokenTtl(): int`, `allowedClientMetadataHosts(): array`, `allowedRedirectUris(): array`, `allowLoopbackRedirects(): bool`, `entityCrudEnabled(): bool`, `privateKey(): string`, `publicKey(): string`, `encryptionKey(): string`. Flow-singleton via `@Flow\InjectConfiguration(path: 'editorAccess')` in een factory-methode `EditorAccessConfiguration::fromFlow()` of via Objects.yaml (keuze voor de bouwer).

- [ ] **Step 1: Write the failing test.** `testDisabledByDefault` (lege settings → `isEnabled() === false`). `testAssertCompleteListsMissingKeys` (enabled zonder `resourceUrl` en sleutels → `getMissingKeys() === ['resourceUrl','oauth.privateKey','oauth.publicKey','oauth.encryptionKey']`). `testIssuerIsOriginOfResourceUrl` (`https://www.rwv.nl/neos/mcp/server` → `https://www.rwv.nl`). `testRejectsNonHttpsResourceUrl` (`http://…` en `https://x:8443/…` → missing key `resourceUrl`, want Claude verbindt alleen op poort 443).
- [ ] **Step 2: Run, expect FAIL** (class not found).
- [ ] **Step 3: Implement.** Zet de settings uit spec §5.7 letterlijk in `Settings.yaml`, met `enabled: false`. Run `composer require mcp/sdk:0.10.* league/oauth2-server:^8.5` in de package (alleen `composer.json`) en daarna `composer update upassist/neos-mcp` in neos8-dev.
- [ ] **Step 4: Run unit tests, expect PASS.** Run ook `./flow flow:cache:flush` en `./flow help` in neos8-dev zonder fouten.
- [ ] **Step 5: Commit** `feat(editor-access): dependencies and configuration`.

### Task 2: REST-gedrag vastleggen (karakterisering)

**Files:**
- Create: `Tests/Functional/Rest/RestCharacterizationTest.php`, `Tests/Functional/Rest/Snapshots/*.json`

**Interfaces:**
- Produces: een snapshot per REST-action (alle publieke `*Action` in `McpBridgeController` en `EntityCrudController`), met een vaste fixture-site uit `Tests/Functional/Fixtures`. Volatiele velden (identifiers, datums, preview-tokens) worden in de test genormaliseerd naar `<id>`, `<date>` en `<token>`.

- [ ] **Step 1:** Schrijf `testActionMatchesSnapshot` met een dataprovider over alle actions en hun happy path, plus per action één foutpad (400 bij een ontbrekend argument, 404 bij een onbekende node). Bestaat een snapshot nog niet, dan schrijft de test hem en faalt hij één keer.
- [ ] **Step 2:** Draai twee keer. Run 1 FAIL (snapshots geschreven), run 2 PASS.
- [ ] **Step 3: Commit** `test: characterize REST responses before service extraction`.

### Task 3: Leesoperaties naar services

**Files:**
- Create: `Classes/Service/Content/ContentReadService.php`, `Classes/Service/BridgeException.php`
- Modify: `Classes/Controller/McpBridgeController.php` (lees-actions worden wrappers)
- Test: `Tests/Functional/Rest/RestCharacterizationTest.php` (ongewijzigd), `Tests/Functional/Service/ContentReadServiceTest.php`

**Interfaces:**
- Produces: `BridgeException(int $statusCode, string $message)` met `getStatusCode(): int`. Op `ContentReadService` dezelfde operaties als de actions, met dezelfde parameters behalve auth, een expliciete `string $workspaceName`, en als resultaat de array die de action nu aan de view geeft: `listSites(): array`, `getSiteContext(?string $site): array`, `listPages(string $workspaceName, ?string $site, array $dimensions): array`, `getPageContent(string $workspaceName, string $nodePath, array $dimensions): array`, `getDocumentProperties(string $workspaceName, string $nodePath, array $dimensions): array`, `listNodeTypes(string $filter): array`, `listPendingChanges(string $workspaceName, ?string $site): array`. Wijken de parameters van een action af, dan volgt de service de action. Leg dat vast in het Interfaces-blok van de PR-beschrijving.
- In de controller vangt de wrapper `BridgeException` op en zet hem om met `throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]))`.

- [ ] **Step 1:** Schrijf `ContentReadServiceTest::testGetPageContentReadsGivenWorkspace` (een node die alleen in workspace `t1` bestaat, wordt gevonden met `t1` en niet met `live`).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3:** Verplaats de logica en gebruik `ContentReadService` vanuit de controller. Gedeelde helpers (`createContext`, `findNode`, `requireNodeInRequestedDimensions`) gaan mee naar een `Classes/Service/Content/NodeLocator.php`.
- [ ] **Step 4:** Draai de servicetest en de karakteriseringstest: PASS, snapshots ongewijzigd.
- [ ] **Step 5: Commit** `refactor: move read operations into ContentReadService`.

### Task 4: Schrijfoperaties, assets en publiceren naar services

**Files:**
- Create: `Classes/Service/Content/ContentWriteService.php`, `Classes/Service/Content/AssetService.php`, `Classes/Service/Content/PublishService.php`
- Modify: `Classes/Controller/McpBridgeController.php`
- Test: karakterisering (ongewijzigd), `Tests/Functional/Service/ContentWriteServiceTest.php`

**Interfaces:**
- Consumes: `BridgeException`, `NodeLocator` (taak 3).
- Produces:
  - `ContentWriteService`: `updateNodeProperty(string $workspaceName, string $contextPath, string $property, string $value, array $dimensions): array`, `createContentNode(…)`, `createDocumentNode(…)`, `moveNode(…)`, `deleteNode(…)`, `createNodeVariant(…)`. De parameters zijn die van de bijbehorende action plus `$workspaceName`, het resultaat is de huidige view-array. De review-status (`emitNodeMutated`) gaat mee naar de service.
  - `AssetService`: `listAssets(string $mediaType, string $tag, int $limit, int $offset): array`, `listAssetTags(): array`, `uploadAsset(UploadSource $source, array $metadata): array`. `UploadSource` heeft drie named constructors: `fromLocalPath(string)`, `fromUrl(string)` en `fromBase64(string $data, string $filename)`.
  - `PublishService`: `publish(string $workspaceName, ?string $site): array`.
  - `ensureMcpWorkspace` blijft in de controller, want alleen ontwikkelaarstoegang gebruikt hem.

- [ ] **Step 1:** Schrijf `ContentWriteServiceTest::testUpdateWritesOnlyGivenWorkspace` (property gewijzigd in `t1`, `live` ongewijzigd) en `PublishServiceTest::testPublishesOnlyGivenWorkspace` (wijzigingen in `t1` en `t2`, publiceer `t1` → `t2` heeft nog openstaande wijzigingen).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3:** Verplaats de logica en maak de controller-actions dun.
- [ ] **Step 4:** Draai alle functionele tests, de bestaande `UploadAssetTest` en `ListAssetsTest`, en de karakterisering: PASS. Draai ook `Tests/Scenarios/dimensions.sh` tegen neos8-dev (geen echte content): exit 0.
- [ ] **Step 5: Commit** `refactor: move write, asset and publish operations into services`.

### Task 5: Redirect-URI's en CIMD-clients

**Files:**
- Create: `Classes/EditorAccess/OAuth/RedirectUriPolicy.php`, `Classes/EditorAccess/OAuth/ClientMetadataResolver.php`, `Classes/EditorAccess/OAuth/Entity/ClientEntity.php` (league `ClientEntityInterface`), `Classes/EditorAccess/OAuth/Repository/ClientRepository.php` (league `ClientRepositoryInterface`)
- Test: `Tests/Unit/EditorAccess/OAuth/RedirectUriPolicyTest.php`, `Tests/Unit/EditorAccess/OAuth/ClientMetadataResolverTest.php`

**Interfaces:**
- Consumes: `EditorAccessConfiguration` (taak 1).
- Produces:
  - `RedirectUriPolicy::isAllowed(string $uri): bool`. Exact gelijk aan een `allowedRedirectUris`-entry, of, als `allowLoopbackRedirects` aan staat, scheme `http`, host exact `localhost` of `127.0.0.1`, een willekeurige poort, pad exact `/callback`, geen userinfo, query of fragment.
  - `ClientMetadataResolver::resolve(string $clientId): ClientEntity`. Gooit `UnknownClient`. De `client_id` moet een https-URL zijn met een host uit `allowedClientMetadataHosts`. Het document wordt opgehaald met een timeout van 5 s en maximaal 64 KiB, en gecachet in Flow-cache `UpAssist_Neos_Mcp_ClientMetadata` (TTL 3600). `client_id` in het document moet gelijk zijn aan de URL. `redirect_uris` mogen alleen bevatten wat `RedirectUriPolicy` toestaat.
  - `ClientRepository::getClientEntity($id)` gebruikt de resolver. `validateClient()` geeft `true` voor publieke clients zonder secret.

- [ ] **Step 1:** Schrijf `RedirectUriPolicyTest` met een dataprovider. Toegestaan: `https://claude.ai/api/mcp/auth_callback`, `http://localhost:3118/callback`, `http://127.0.0.1:1/callback`. Geweigerd: alle URI's uit Review Focus 2, plus `https://localhost:3118/callback`, `http://localhost:3118/callback?x=1` en `http://localhost:3118/other`. Schrijf `ClientMetadataResolverTest` met een gestubde HTTP-client: `testRejectsHostNotOnAllowlist`, `testRejectsHttpClientId`, `testRejectsMismatchingClientIdInDocument`, `testRejectsDisallowedRedirectUri`, `testRejectsOversizedDocument`, `testCachesDocument` (twee keer resolven geeft één fetch).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.** Gebruik voor het ophalen de PSR-18-client via `php-http/discovery` (komt al mee met `mcp/sdk`).
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(editor-access): CIMD client resolution and redirect URI policy`.

### Task 6: Token-opslag, sleutels en authorization server

**Files:**
- Create: `Classes/EditorAccess/OAuth/Entity/{AccessTokenEntity,RefreshTokenEntity,AuthCodeEntity,ScopeEntity,UserEntity}.php` (league-interfaces), `Classes/EditorAccess/OAuth/Domain/{AccessTokenRecord,RefreshTokenRecord,AuthCodeRecord}.php` (Doctrine-entities), `Classes/EditorAccess/OAuth/Repository/{AccessTokenRepository,RefreshTokenRepository,AuthCodeRepository,ScopeRepository}.php`, `Classes/EditorAccess/OAuth/AuthorizationServerFactory.php`, `Classes/EditorAccess/OAuth/KeyProvider.php`, `Classes/Command/McpCommandController.php` (bestaat nog niet op 1.x), `Migrations/Mysql/Version20261126…php`, `Migrations/Postgresql/Version20261126…php`
- Test: `Tests/Functional/EditorAccess/OAuth/TokenRepositoryTest.php`, `Tests/Unit/EditorAccess/OAuth/KeyProviderTest.php`

**Interfaces:**
- Consumes: `EditorAccessConfiguration`, `ClientRepository`.
- Produces:
  - Op de records: `AccessTokenRecord{tokenId, accountIdentifier, clientId, scopes: string[], expiresAt, revokedAt?, lastUsedAt?}`, en voor refresh tokens en codes hetzelfde idee.
  - `AccessTokenRepository::isAccessTokenRevoked(string $id): bool`, plus extra `revokeAllForAccount(string $accountIdentifier): int`, `findActiveGroupedByClient(?string $accountIdentifier): array` (voor taak 13) en `touch(string $tokenId): void`.
  - `ScopeRepository` kent alleen de drie scopes uit de Global Constraints. `finalizeScopes` geeft de gevraagde scopes terug, of alle drie als er geen zijn gevraagd.
  - `AuthorizationServerFactory::create(): \League\OAuth2\Server\AuthorizationServer` met `AuthCodeGrant` (code-TTL 600 s, PKCE verplicht) en `RefreshTokenGrant`, met de TTL's uit de config en rotatie aan.
  - `KeyProvider::privateKey(): CryptKey`, `publicKey(): CryptKey`, `encryptionKey(): string`. Een setting die begint met `-----BEGIN` is de sleutel zelf, anders is het een bestandspad.
  - CLI: `./flow mcp:generateKeys [--path=<dir>]` schrijft `private.key` (0600) en `public.key` naar `Data/Persistent/UpAssist.Neos.Mcp/` en print een encryption key. Zonder `--path` print het commando ook de `.env`-regels.

- [ ] **Step 1:** Schrijf `TokenRepositoryTest`: `testPersistAndRevoke`, `testRevokeAllForAccount` (2 van 3 tokens van account A), `testExpiredTokenIsNotActive`. Schrijf `KeyProviderTest`: `testReadsInlineKey`, `testReadsKeyFile`, `testRejectsWorldReadableKeyFile` (`0644` → exception).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.** Maak de migraties met `./flow doctrine:migrationgenerate` en houd alleen de eigen tabellen `upassist_neos_mcp_*` over.
- [ ] **Step 4:** Run, expect PASS. `./flow doctrine:migrate` in neos8-dev zonder fouten.
- [ ] **Step 5: Commit** `feat(editor-access): token storage, keys and authorization server`.

### Task 7: Metadata, authorize en toestemmingsscherm

**Files:**
- Create: `Classes/EditorAccess/Controller/OAuthController.php` (`authorizeAction`, `consentAction`, `metadataAction`), `Resources/Private/Templates/EditorAccess/OAuth/{Consent,NoAccess,Error}.html`, `Resources/Private/Translations/{en,nl}/EditorAccess.xlf`
- Modify: `Configuration/Routes.yaml`, `Configuration/Settings.yaml` (de OAuth-controller onder het request pattern van provider `Neos.Neos:Backend`, zodat de Neos-sessielogin werkt en een niet-ingelogde gebruiker via `/neos/login` terugkomt op dezelfde authorize-URL), `Configuration/Policy.yaml`
- Test: `Tests/Functional/EditorAccess/OAuth/AuthorizeFlowTest.php`

**Interfaces:**
- Consumes: `AuthorizationServerFactory`, `EditorAccessConfiguration`.
- Produces:
  - Routes: `GET .well-known/oauth-authorization-server` → `metadataAction`, `GET neos/mcp/oauth/authorize` → `authorizeAction`, `POST neos/mcp/oauth/authorize` → `consentAction`. Elke route geeft `503` met `{"error":"editor_access_misconfigured","missing":[…]}` als `assertComplete()` faalt, en `404` als de functie uit staat.
  - Policy: privilege target `UpAssist.Neos.Mcp:EditorAccess` (de actions in `OAuthController` behalve `metadataAction`, en `McpServerController`, zie taak 10) en rol `UpAssist.Neos.Mcp:EditorAccess` met GRANT. Geen andere rol krijgt hem.
  - Metadata-JSON met precies deze velden: `issuer`, `authorization_endpoint`, `token_endpoint`, `revocation_endpoint`, `response_types_supported: ["code"]`, `grant_types_supported: ["authorization_code","refresh_token"]`, `code_challenge_methods_supported: ["S256"]`, `token_endpoint_auth_methods_supported: ["none"]`, `client_id_metadata_document_supported: true`, `scopes_supported: ["neos:read","neos:write","neos:publish"]`, `authorization_response_iss_parameter_supported: true`.
  - Toestemmingsscherm, NL-tekst: "Claude wil namens jou (%naam%) werken op %sites%: content lezen, wijzigen in je eigen AI-workspace en publiceren als je daarom vraagt." Knoppen "Toestaan" en "Weigeren". Het scherm heeft een CSRF-token en de huisstijl van de Neos-backend.
  - Na "Toestaan": redirect naar `redirect_uri` met `code`, `state` en `iss` (= `issuer`). Na "Weigeren": `error=access_denied`.

- [ ] **Step 1:** Schrijf `AuthorizeFlowTest`: `testMetadataDocument` (velden exact), `testUnauthenticatedRedirectsToNeosLogin`, `testUserWithoutRoleSeesNoAccessPage` (Review Focus 1: status 403, de NL-tekst uit Review Focus 1, geen `code` in een redirect), `testConsentAllowRedirectsWithCodeAndIss`, `testConsentDenyRedirectsWithAccessDenied`, `testRejectsMissingPkce`, `testRejectsPlainPkce`, `testDisabledReturns404`, `testMisconfiguredReturns503WithMissingKeys`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.** Zet het Flow-request om naar PSR-7 voor league (`validateAuthorizationRequest`). De gevalideerde `AuthorizationRequest` gaat tussen GET en POST in de Flow-sessie, onder de key `UpAssist.Neos.Mcp.pendingAuthorization`.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(editor-access): OAuth metadata, authorize and consent`.

### Task 8: Token- en revoke-endpoint

**Files:**
- Modify: `Classes/EditorAccess/Controller/OAuthController.php` (`tokenAction`, `revokeAction`), `Configuration/Routes.yaml`
- Test: `Tests/Functional/EditorAccess/OAuth/TokenFlowTest.php`

**Interfaces:**
- Produces: `POST neos/mcp/oauth/token` (`application/x-www-form-urlencoded`) en `POST neos/mcp/oauth/revoke` (RFC 7009, altijd `200`). Beide routes zijn zonder CSRF-check en zonder sessie. Fouten gaan als JSON volgens RFC 6749 (`invalid_grant`, `invalid_request`, …).

- [ ] **Step 1:** Schrijf `TokenFlowTest`: `testCodeExchangeReturnsTokens` (`expires_in` 3600, `token_type` Bearer, `refresh_token` aanwezig), `testCodeCanBeUsedOnce`, `testWrongVerifierFails`, `testRefreshRotates` (de nieuwe refresh token werkt, de oude geeft `invalid_grant`), `testRevokeMakesAccessTokenRevoked`, `testRespondsWithin10Seconds` (assert dat de duur onder 10 s blijft).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement** met `respondToAccessTokenRequest` van league. Voor revoke markeer je de access token en de gekoppelde refresh token.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(editor-access): token and revoke endpoints`.

### Task 9: Tokens controleren en het Neos-account authenticeren

**Files:**
- Create: `Classes/EditorAccess/Security/AccessTokenVerifier.php`, `Classes/EditorAccess/Security/VerifiedAccessToken.php`, `Classes/EditorAccess/Security/EditorAccessTokenProvider.php` (Flow `AbstractProvider` voor `BearerToken`), `Classes/EditorAccess/Mcp/TokenValidator.php` (implementeert `Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface`)
- Modify: `Configuration/Settings.yaml` (provider `UpAssist.Neos.Mcp:EditorAccess`, request pattern alleen `UpAssist\Neos\Mcp\EditorAccess\Controller\McpServerController`)
- Test: `Tests/Functional/EditorAccess/Security/EditorAccessTokenProviderTest.php`

**Interfaces:**
- Consumes: `KeyProvider`, `AccessTokenRepository`.
- Produces:
  - `AccessTokenVerifier::verify(string $jwt): VerifiedAccessToken`. Gooit `InvalidAccessToken` met `getReason(): string`. Controleert de handtekening, `exp`, of de token is ingetrokken, of het account actief is (`AccountRepository::findActiveByAccountIdentifierAndAuthenticationProviderName($sub, 'Neos.Neos:Backend')`), en of dat account de rol `UpAssist.Neos.Mcp:EditorAccess` heeft. Bij succes roept hij `touch()` aan.
  - `VerifiedAccessToken{tokenId: string, account: Account, clientId: string, scopes: string[]}`.
  - De provider authenticeert het echte `Account`, met diens eigen rollen.
  - `TokenValidator::validate()` geeft bij succes `AuthorizationResult::allow(new AccessToken($scopes, ['sub' => …, 'client_id' => …]))` terug en anders `unauthorized('invalid_token', $reason)`.

- [ ] **Step 1:** Schrijf `testValidTokenAuthenticatesAccountWithItsRoles`, `testRevokedTokenRejected`, en voor Review Focus 3: `testDeactivatedAccountRejected`, `testRoleRemovedRejected` en `testDeletedAccountRejected`. Schrijf ook `testExpiredTokenRejected` en `testDeveloperTokenStillWorksOnRestEndpoints` (de bestaande instance-token op `/neos/mcp/listSites` → 200).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(editor-access): access token verification and Flow authentication`.

### Task 10: MCP-endpoint

**Files:**
- Create: `Classes/EditorAccess/Controller/McpServerController.php`, `Classes/EditorAccess/Mcp/McpServerFactory.php`, `Classes/EditorAccess/Mcp/Instructions.php`, `Classes/EditorAccess/Mcp/ToolRegistry.php`, `Configuration/Caches.yaml` (`UpAssist_Neos_Mcp_Sessions`, file-backend)
- Modify: `Configuration/Routes.yaml`
- Test: `Tests/Functional/EditorAccess/Mcp/McpEndpointTest.php`

**Interfaces:**
- Consumes: `TokenValidator`, `EditorAccessConfiguration`.
- Produces:
  - Routes: `neos/mcp/server` (POST/GET/DELETE), plus `GET .well-known/oauth-protected-resource` en `GET .well-known/oauth-protected-resource/neos/mcp/server`, allemaal naar `McpServerController::handleAction`.
  - `McpServerFactory::create(EditorContext $context): \Mcp\Server\Server`. Daarin: `setServerInfo('UpAssist.Neos.Mcp', <packageversie>)`, `setInstructions(Instructions::forContext($context))`, `setSession(new Psr16SessionStore(<Flow PSR-16 cache>, 'mcp-', 3600))`, `setSessionLock(new FileSessionLock(<Data/Temporary/…/McpSessionLocks>))`, en de tools via `ToolRegistry::registerAll(Builder $builder, EditorContext $context): void`.
  - `EditorContext{account: Account, user: \Neos\Neos\Domain\Model\User, scopes: string[]}`.
  - Transport: `new StreamableHttpTransport($psrRequest, middleware: [new ProtectedResourceMetadataMiddleware($metadata), new AuthorizationMiddleware($validator, $metadata, $scopePolicy)])`. Daarbij is `$metadata = new ProtectedResourceMetadata(resource: resourceUrl, authorizationServers: [issuer], scopesSupported: [drie scopes])` en `$scopePolicy = new ScopePolicy(default: ['neos:read'], tools: <uit ToolRegistry>)`.
  - De controller stuurt de headers vóór hij de body leest (waarschuwing in de SDK-docs).
  - Instructies, NL en EN, vast als tekst: "Dit is redacteurtoegang tot Neos voor %naam% (rollen: %rollen%). Wijzigingen komen in de AI-workspace '%workspace%'. De redacteur bekijkt ze in de Neos UI door naar die workspace te wisselen. Publiceer alleen als de gebruiker daar expliciet om vraagt."

- [ ] **Step 1:** Schrijf `McpEndpointTest`: `testNoTokenGives401WithResourceMetadataChallenge` (header bevat `resource_metadata="https://<host>/.well-known/oauth-protected-resource/neos/mcp/server"`), `testProtectedResourceMetadataBothPaths` (`resource` exact gelijk aan `resourceUrl`), `testInitializeReturnsServerInfoAndInstructions`, `testToolsListIsEmptyRegistryForNow` (taak 12 vult hem), `testSessionSurvivesAcrossRequests` (initialize en daarna `tools/list` met `Mcp-Session-Id`).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(editor-access): MCP endpoint on mcp/sdk`.

### Task 11: AI-workspace per gebruiker (Neos 8)

**Files:**
- Create: `Classes/Service/AiWorkspaceService.php` (Neos 8-specifiek, **niet** onder `EditorAccess/`)
- Test: `Tests/Functional/Service/AiWorkspaceServiceTest.php`

**Interfaces:**
- Produces: `AiWorkspaceService::workspaceNameFor(User $user): string` (afleiding uit de Global Constraints) en `AiWorkspaceService::ensureFor(User $user): Workspace` (maakt de workspace aan als hij er niet is: base `live`, `setOwner($user)`, titel `AI – <volledige naam>`, persist).

- [ ] **Step 1:** Schrijf `testCreatesPrivateWorkspaceOnFirstCall` (naam, titel, base en eigenaar), `testIdempotent`, `testRecreatedAfterDeletion`, `testOtherEditorCannotRead` (`UserService::currentUserCanReadWorkspace` als een andere redacteur → false), `testAdministratorCannotReadButCanManage`, en `testNameIsStableWhenUserIsRenamed`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(editor-access): private AI workspace per user`.

### Task 12: MCP-tools

**Files:**
- Modify in de client (`/Volumes/Projects/_packages/neos-mcp-client`): `package.json` (script `export-tools`), `src/exportTools.ts`
- Create: `Tests/Fixtures/client-tools.json` (gegenereerd), `Classes/EditorAccess/Mcp/Tool/*.php` (één klasse per tool), `Classes/EditorAccess/Mcp/Tool/RemoteUrlGuard.php`
- Modify: `Classes/EditorAccess/Mcp/ToolRegistry.php`
- Test: `Tests/Functional/EditorAccess/Mcp/ToolParityTest.php`, `Tests/Functional/EditorAccess/Mcp/ToolBehaviourTest.php`, `Tests/Unit/EditorAccess/Mcp/RemoteUrlGuardTest.php`

**Interfaces:**
- Consumes: de services uit taak 3 en 4, `AiWorkspaceService::ensureFor`, `EditorContext`.
- Produces:
  - `npm run export-tools` schrijft `[{name, description, inputSchema}]` van alle client-tools naar stdout, en dat gaat naar `Tests/Fixtures/client-tools.json`.
  - Tools in redacteurtoegang: alle client-tools **behalve** `neos_setup_workspace`, `neos_get_preview_url` en `neos_restart`. De entity-CRUD-tools komen er alleen bij als `entityCrudEnabled()` aan staat én het account `UpAssist.Neos.Mcp:EntityCrud` heeft.
  - Het schema is gelijk aan de fixture, **zonder** de property `workspace`. Bij `neos_upload_asset` valt ook de bron `path` weg.
  - Scopes per tool: lezen `neos:read`, wijzigen en uploaden `neos:write`, `neos_publish_changes` `neos:publish`.
  - Beschrijvingen zijn gelijk aan de fixture, plus de vaste aanvullingen uit spec §5.3. Bij publish: "Alleen aanroepen als de gebruiker expliciet om publiceren vraagt. Concepten in de persoonlijke workspace gaan nooit mee. Heeft de redacteur dezelfde node ook zelf gewijzigd, dan wint wie het laatst publiceert."
  - Een `BridgeException` of een node-privilege-fout wordt een tool-resultaat met `isError: true` en de melding als tekst.
  - `RemoteUrlGuard::assertAllowed(string $url): void`: alleen `https`, en geen host die naar een loopback-, private- of link-local-adres resolvet (IPv4 en IPv6). De download is maximaal de bestaande uploadlimiet van de bridge, of 20 MiB als die er niet is.

- [ ] **Step 1:** Schrijf de tests:
  - `ToolParityTest::testToolsMatchClientFixture`: names, descriptions en schema's gelijk, met de uitzonderingen hierboven.
  - `ToolBehaviourTest::testWritesGoToAiWorkspace`: `neos_update_node_property` → wijziging in `mcp-…` en niet in `user-<naam>` of `live`.
  - `testPublishPublishesOnlyAiWorkspace`: een handmatige wijziging in `user-<naam>` blijft ongepubliceerd.
  - `testMissingEditPrivilegeReturnsToolError` (Review Focus 4): `isError` is true, de node is ongewijzigd, er is geen 500.
  - `testPublishRequiresPublishScope`: 403 `insufficient_scope`.
  - `testUploadAssetRejectsPath`.
  - `RemoteUrlGuardTest` met `http://`, `https://127.0.0.1`, `https://10.0.0.1`, `https://[::1]` en `https://localhost` → geweigerd, en een publieke host (gestubde DNS) → toegestaan.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.** Elke tool-klasse vertaalt zijn argumenten naar een service-aanroep, met `AiWorkspaceService::ensureFor($context->user)->getName()` als workspace.
- [ ] **Step 4: Run, expect PASS.** Draai daarna handmatig in neos8-dev, met een redacteur die de rol heeft: `claude mcp add --transport http neos8 https://<neos8-dev *.localhost-host>/neos/mcp/server`, doorloop de login, laat Claude een tekst aanpassen, en controleer in de Neos UI dat de wijziging en het review-bolletje in de AI-workspace staan.
- [ ] **Step 5: Commit** in de client (`feat: export-tools script`) en in de bridge (`feat(editor-access): MCP tools`).

### Task 13: Backendmodule "AI-assistent"

**Files:**
- Create: `Classes/EditorAccess/Controller/Module/AiAssistantController.php`, `Resources/Private/Templates/EditorAccess/Module/AiAssistant/{Index,Admin}.html`, vertalingen in `EditorAccess.xlf`
- Modify: `Configuration/Settings.yaml` (module onder `Neos.Neos.modules`, alleen zichtbaar met privilege `UpAssist.Neos.Mcp:EditorAccess`), `Configuration/Policy.yaml` (admin-overzicht via `Neos.Neos:Administrator`)
- Test: `Tests/Functional/EditorAccess/Module/AiAssistantModuleTest.php`

**Interfaces:**
- Consumes: `AccessTokenRepository::findActiveGroupedByClient`, `revokeAllForAccount`, `EditorAccessConfiguration::resourceUrl()`.
- Produces: `indexAction` toont de connector-URL met een kopieerknop, drie stappen per Claude-product (claude.ai/Desktop: Customize → Connectors → Add custom connector; Claude Code: `claude mcp add --transport http <naam> <url>`), de opmerking dat bij Team of Enterprise een Owner de connector eerst moet toevoegen, en de eigen verbindingen (client, sinds, laatst gebruikt, "Intrekken"). `revokeAction(string $clientId)` trekt alle tokens van de huidige gebruiker voor die client in. `adminAction` en `adminRevokeAction(string $accountIdentifier, string $clientId)` doen hetzelfde voor alle gebruikers.

- [ ] **Step 1:** Schrijf `testEditorSeesUrlAndOwnConnections`, `testEditorRevokeOnlyAffectsOwnTokens`, `testEditorCannotOpenAdmin` (403), en `testModuleHiddenWithoutRole`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.** Open de module daarna in neos8-dev in de built-in browser via een `*.localhost`-host en controleer de NL-teksten.
- [ ] **Step 5: Commit** `feat(editor-access): AI assistant backend module`.

### Task 14: `mcp:checkEditorAccess`

**Files:**
- Modify: `Classes/Command/McpCommandController.php`
- Create: `Classes/EditorAccess/Controller/DiagnosticsController.php` met route `GET neos/mcp/diagnostics/echo-auth`. Die geeft `{"authorizationHeaderReceived": bool}` terug en verder niets, en de inhoud van de header nooit. De controller valt buiten de request patterns van beide MCP-providers, en een privilege target met GRANT voor `Neos.Flow:Everybody` maakt hem bereikbaar zonder login. De route bestaat alleen als redacteurtoegang aan staat.
- Test: `Tests/Unit/Command/CheckEditorAccessTest.php` (met een gestubde HTTP-client)

**Interfaces:**
- Produces: `./flow mcp:checkEditorAccess [<url>]`. De standaard-URL is `resourceUrl`. Het commando controleert vier dingen: de config is compleet, de metadata-URL's geven `200`, `echo-auth` met `Authorization: Bearer test` geeft `true`, en de poort is 443. Bij een fout op de header print het letterlijk `fastcgi_param HTTP_AUTHORIZATION $http_authorization;` (nginx) en `CGIPassAuth On` (Apache). Bij succes is de exit code 0, anders 1.

- [ ] **Step 1:** Schrijf `testReportsMissingAuthorizationHeader` (Review Focus 5: exit 1, en de output bevat beide regels), `testReportsNon443Port`, en `testAllGreenExitsZero`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.** Draai het commando daarna ook tegen neos8-dev.
- [ ] **Step 5: Commit** `feat(editor-access): mcp:checkEditorAccess command`.

### Task 15: Documentatie, CI en pariteit

**Files:**
- Modify: `README.md`, `CHANGELOG.md` (sectie "Unreleased – Editor access", niet getagd), `.github/workflows/ci.yml`
- Create: `.github/pull_request_template.md`
- Modify in de client: `README.md` (bovenaan: "Alleen voor ontwikkelaarstoegang. Redacteuren hebben dit niet nodig: zie Editor access in de bridge.")

**Interfaces:**
- Produces:
  - README: begint met "Welke toegang heb je nodig?" en de tabel uit spec §3. Daarna een sectie "Editor access" met installatie, `mcp:generateKeys`, settings, server (header en Anthropic-IP's `160.79.104.0/21` en `153.61.208.0/20`, poort 443), rol toekennen en `mcp:checkEditorAccess`. De compatibiliteitstabel krijgt een kolom "Editor access" (1.4+ / 2.6+). De Testing-sectie noemt de nieuwe tests.
  - PR-template met het vinkje "Ook in `1.x` / `main`, of bewust niet (reden)".
  - CI: de PHP-versie gaat naar `8.2`, en er komt een `composer validate` voor de nieuwe requires. De CI-job die `Classes/EditorAccess/` vergelijkt met `main` komt in plan 2, als die map er ook staat.

- [ ] **Step 1:** Schrijf de documentatie. Check de README op de begrippen uit de Global Constraints (`grep -c "Editor access"` > 0, `grep -c "Developer access"` > 0).
- [ ] **Step 2:** Draai CI lokaal: `composer validate --no-check-publish --strict`, en php-lint op `Classes` en `Tests`. Beide zonder fouten.
- [ ] **Step 3:** Draai de volledige unit- en functionele suite: PASS.
- [ ] **Step 4: Commit** in de bridge (`docs: editor access`) en in de client (`docs: developer access only`).

---

## Na dit plan

- Plan 2 schrijven: de port naar `main` (Neos 9, 2.6.0), met `neos_sync_workspace` en de CI-vergelijking van `Classes/EditorAccess/`.
- Uitrol rwv.nl volgens spec §6, pas nadat 1.4.0 en 2.6.0 samen zijn uitgebracht.
