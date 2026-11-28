# Redacteurtoegang voor UpAssist.Neos.Mcp (1.4.0 en 2.6.0)

Status: ontwerp, ter goedkeuring
Datum: 2026-11-26
Geldt voor: `upassist/neos-mcp` 1.4.0 (branch `1.x`, Neos 8.3/8.4) en 2.6.0 (branch `main`, Neos 9.0–9.2)
Eerste klant: rwv.nl (Neos 8.3.36, Flow 8.3.23, PHP 8.5, Nash-VPS met Plesk)

## 1. Waarom

Redacteuren moeten de AI kunnen inzetten voor hun content in Neos. De huidige opzet is daar niet geschikt voor:

- Er moet lokaal Node draaien met de stdio-client `@upassist/neos-mcp` en een JSON-config. Dat is geen werk voor een redacteur.
- Er is één gedeelde token per installatie, standaard met de rol `Neos.Neos:Administrator`. Wat iemand doet staat niet op diens naam, je kunt rechten niet per persoon beperken en je kunt één persoon niet de toegang ontnemen.
- Alle AI-wijzigingen komen in één gedeelde `mcp`-workspace en zijn in de Neos UI van de redacteur niet als eigen wijzigingen te zien.

Na deze release voegt een redacteur in Claude (claude.ai, Claude Desktop, of Claude Code) een connector toe met de URL van de site. Daarna logt de redacteur in met het eigen Neos-account en werkt de AI met precies de rechten van die redacteur, in een eigen AI-workspace van die redacteur (`mcp-<gebruiker>`).

## 2. Doelen, niet-doelen, anti-doelen

**Doelen**
- Een redacteur verbindt zonder installatie: URL invoeren, inloggen met het Neos-account, toestemming geven.
- Elke actie draait als die Neos-gebruiker, met diens rollen en node-privileges.
- Wijzigingen van de AI komen in een eigen, privé AI-workspace per gebruiker. Ze staan los van wat de redacteur zelf in de persoonlijke workspace doet. De redacteur bekijkt ze met wat Neos standaard heeft: in de Neos UI naar die workspace wisselen. Daar staan de oranje review-bolletjes (als de mixin aan staat) en de gewone markeringen voor ongepubliceerde wijzigingen.
- Publiceren werkt zoals nu: de AI publiceert alleen als de gebruiker daar expliciet om vraagt, en alleen voor zover de rol van de gebruiker dat toestaat. "Publiceren" betekent het werk in de AI-workspace, nooit de handmatige concepten van de redacteur.
- Er komt geen anonieme preview-link in redacteurtoegang. Wie die wil, gebruikt een bestaand preview-package voor Neos.
- Neos 8 en Neos 9 krijgen deze functie tegelijk en werken hetzelfde.
- Toegang is per gebruiker in te trekken.

**Niet-doelen**
- Een chat-interface in de Neos UI.
- Een externe identity provider (Keycloak, Entra, Auth0). Neos zelf is de identity provider.
- Een vermelding in de connector-directory van Claude.
- Toegang per token beperken tot bepaalde sites, verder dan wat de Neos-rollen al doen.
- Neos-versies onder 8.3.

**Anti-doelen** (dit mag nooit gebeuren, ook niet als het verder technisch werkt)
- De AI kan iets wat de ingelogde redacteur in de Neos UI niet kan.
- Wijzigingen komen live zonder dat de gebruiker om publiceren heeft gevraagd.
- Een redacteur krijgt toch een gedeelde token of een lokale installatie nodig.
- Ontwikkelaarstoegang (stdio-client, instance-token, REST-endpoints) gaat stuk of verandert van gedrag.

## 3. Begrippen (overal letterlijk zo gebruiken)

| | **Ontwikkelaarstoegang** (Developer access) | **Redacteurtoegang** (Editor access) |
|---|---|---|
| Voor wie | Developers, automatisering | Redacteuren |
| Verbinden | stdio-client `@upassist/neos-mcp` → REST `/neos/mcp/*` | Remote MCP-endpoint `/neos/mcp/server` (Streamable HTTP) |
| Inloggen | Instance-token `NEOS_MCP_BRIDGE_TOKEN` | OAuth 2.1 met het eigen Neos-account |
| Rechten | Ingestelde rol (standaard Administrator) | Rollen van die gebruiker |
| Workspace | Gedeelde `mcp`-workspace | Privé AI-workspace `mcp-<gebruiker>` per gebruiker |
| Aanzetten | Token zetten | `editorAccess.enabled: true` en een rol toekennen |

Deze namen komen terug in de README, de changelog, de settings-keys, de backendmodule, de vertalingen en de `instructions` van de server.

## 4. Aanpak

### Overwogen

1. **MCP-endpoint in de Neos-package, gebouwd op `mcp/sdk`, met `league/oauth2-server` als authorization server in Neos** (gekozen).
2. **Een eigen, minimale MCP- en OAuth-implementatie.** Afgevallen: we gebruiken bestaande tooling (keuze van Henjo), en OAuth zelf bouwen is foutgevoelig security-werk.
3. **De Node-client centraal hosten als gateway.** Afgevallen: dan is er een extra dienst te hosten en te beveiligen, en inloggen per gebruiker moet alsnog in de bridge.
4. **Een externe IdP voor OAuth.** Afgevallen: redacteuren bestaan al als Neos-gebruikers. Een tweede account per redacteur en een koppeling tussen die twee is te zwaar voor sites als rwv.nl.

### Waarom `mcp/sdk` niet alles doet

`mcp/sdk` (v0.10.0, PHP ^8.2, nog experimenteel) is bewust alleen **resource server** (ADR 0001 en 0002 in die repo). De SDK controleert bearer tokens, serveert Protected Resource Metadata (RFC 9728), stuurt `WWW-Authenticate`-challenges en handhaaft scopes. Tokens uitgeven, clients registreren en het loginscherm doet hij niet. Dat deel doet `league/oauth2-server`, met de Neos-login als inlogscherm. Een dry-run van `composer require mcp/sdk:0.10.0 league/oauth2-server` in de Neos 8.3- en de Neos 9-dev-install geeft geen conflicten. League komt daarbij uit op 8.5.5.

## 5. Ontwerp

### 5.1 Overzicht

```
Claude (claude.ai / Desktop: vanuit Anthropic-cloud; Claude Code: vanaf de eigen machine)
   │  Streamable HTTP + Authorization: Bearer <access token>
   ▼
/neos/mcp/server  ── Flow-route → controller → PSR-7 request
   │  mcp/sdk: AuthorizationMiddleware (eigen token-validator) → StreamableHttpTransport → Server
   │  Flow security context: geauthenticeerd als het Neos-account van de token
   ▼
MCP-tools (PHP) → dezelfde service-laag als de REST-controller → ContentRepository (AI-workspace mcp-<gebruiker>)

OAuth (league/oauth2-server, in dezelfde package):
/.well-known/oauth-protected-resource      (mcp/sdk ProtectedResourceMetadataMiddleware)
/.well-known/oauth-authorization-server    (eigen, RFC 8414)
/neos/mcp/oauth/authorize                  (Neos-login + toestemmingsscherm)
/neos/mcp/oauth/token                      (authorization_code + refresh_token)
/neos/mcp/oauth/revoke                     (RFC 7009)
```

### 5.2 MCP-endpoint

- De route `/neos/mcp/server` handelt POST, GET en DELETE af. Ze zet het Flow-request om naar PSR-7 (Flow 8 en 9 zijn al PSR-7) en geeft het aan `StreamableHttpTransport` van de SDK. De response gaat weer terug als PSR-7. Let op de waarschuwing in de SDK-docs: stuur de headers voordat de body wordt gelezen, anders gaan gestreamde responses mis.
- Sessies: PHP-FPM draait met meerdere workers, dus geen `FileSessionStore` per proces. Implementeer de session-store-interface van de SDK op een Flow-cache (`UpAssist_Neos_Mcp_Sessions`, standaard file-backend in `Data/Temporary`, instelbaar).
- Protocol: de SDK ondersteunt de `initialize`-handshake (2025-11-25) en de stateless revisie 2026-07-28. Claude ondersteunt volgens zijn docs de auth-specs 2025-03-26, 2025-06-18 en 2025-11-25. Beide eras staan aan, en de SDK onderhandelt.
- De server meldt zich met `serverInfo` `UpAssist.Neos.Mcp` en de packageversie. Zijn `instructions` (dynamisch per gebruiker) bevatten: dat dit redacteurtoegang is, de naam en rollen van de gebruiker, de site(s), dat wijzigingen in de AI-workspace `mcp-<gebruiker>` komen en de redacteur ze in de Neos UI bekijkt door naar die workspace te wisselen, en dat publiceren alleen gebeurt als de gebruiker er expliciet om vraagt.
- Het endpoint moet op poort 443 draaien, want Claude verbindt niet met een andere poort. De canonieke URL komt uit de setting `editorAccess.resourceUrl` en moet **exact** gelijk zijn aan de `resource` in de Protected Resource Metadata. Hij wordt nooit afgeleid van de `Host`-header.
- Een nieuwe adapter-namespace (`UpAssist\Neos\Mcp\EditorAccess\Mcp\`) is de enige plek die `Mcp\*`-klassen van de SDK aanraakt. De SDK wordt gepind op `0.10.*`. Een SDK-upgrade is zo een wijziging op één plek, in beide branches.

### 5.3 Tools

- Elke tool die de stdio-client nu heeft, krijgt een PHP-tegenhanger met **dezelfde naam, beschrijving en input-schema** (`neos_list_sites`, `neos_get_page_content`, `neos_update_node_property`, …). Bron is de huidige client (`neos-mcp-client/src/tools/*.ts`).
- De tools roepen dezelfde logica aan als de REST-actions. Daarvoor gaat de logica uit `McpBridgeController` (1.500 regels in beide lijnen) naar services. De REST-actions worden dunne wrappers om die services, zonder verandering in gedrag. Dat is de grootste klus en moet in beide branches gebeuren.
- Verschillen in redacteurtoegang:
  - **Geen `workspace`-parameter.** De tools schrijven en lezen altijd in de AI-workspace van de gebruiker (en lezen live waar dat nu ook zo is).
  - `neos_setup_workspace` bestaat niet. De AI-workspace wordt bij de eerste aanroep van een tool automatisch aangemaakt (zie §5.3a).
  - `neos_get_preview_url` bestaat niet. Bekijken gaat via de Neos UI (zie §2).
  - `neos_upload_asset` accepteert `url` en `base64`, geen `path`: de server kan niet bij bestanden van de gebruiker. Remote URL's worden server-side opgehaald, alleen `https`, met een maximale grootte, en interne en private IP's worden geweigerd (SSRF).
  - De tools voor entity-CRUD zitten standaard **niet** in redacteurtoegang, want ze zijn op admin-niveau. Ze zijn aan te zetten via `editorAccess.tools.entityCrud: true`, en dan nog alleen voor rollen met de privilege target `UpAssist.Neos.Mcp:EntityCrud`.
  - `neos_publish_changes` publiceert de AI-workspace naar zijn base workspace (live), optioneel per site, zoals nu. In de toolbeschrijving staat: "Alleen aanroepen als de gebruiker expliciet om publiceren vraagt." Concepten in de persoonlijke workspace van de redacteur gaan nooit mee.
  - `neos_list_pending_changes` toont de wijzigingen in de AI-workspace.
- **Workspace achter op de base (Neos 9):** de tools rebasen nooit uit zichzelf. Schrijven in een verouderde workspace mag, want Neos 9 staat dat toe. Kan `neos_publish_changes` niet publiceren door een conflict of een verouderde workspace, dan breekt de tool af met een melding die zegt wat er speelt.
  - Nieuwe tool `neos_sync_workspace` (alleen Neos 9). De redacteur kan de AI vragen om bij te werken ("je mag rebasen"). Standaard is dat een gewone rebase. Geeft die conflicten, dan meldt de tool welke nodes conflicteren en past hij niets aan.
  - Een rebase met `force: true` gooit de conflicterende wijzigingen weg. De toolbeschrijving zegt dat de AI dit alleen mag doen als de gebruiker het expliciet vraagt, en pas nadat de AI heeft genoemd welke wijzigingen verloren gaan.
  - Neos 8 kent geen rebase, dus daar bestaat deze tool niet. Dit verschil zit in Neos zelf en is geen afwijking van de pariteitsregel.
- Tool-resultaten blijven onder de limiet van Claude (ongeveer 150.000 tekens op claude.ai en Desktop). Lijsten krijgen paginering als dat nodig is.

### 5.3a De AI-workspace per gebruiker

- **Naam:** `mcp-` gevolgd door een afleiding van de gebruiker, die stabiel blijft als de gebruiker een andere naam krijgt. Neos 9 stelt eisen aan een `WorkspaceName` (kleine letters, `a-z0-9-`, beperkte lengte). Hoe de afleiding precies gaat, bepaalt de bouwer, maar hij is in beide lijnen hetzelfde. **Titel:** "AI – <volledige naam>". **Base:** live.
- **Aanmaken:** automatisch bij de eerste aanroep van een tool, als de gebruiker die workspace nog niet heeft. Is de workspace verwijderd (bijvoorbeeld door een administrator), dan wordt hij bij de volgende aanroep opnieuw aangemaakt.
- **Zichtbaarheid:** privé, met de gebruiker als eigenaar. De bridge voegt **geen** extra toegang toe en volgt de standaardregels van Neos, die per lijn iets verschillen:
  - Neos 8: een workspace met een eigenaar is privé. Alleen de eigenaar kan hem lezen en in de UI selecteren (`UserService::currentUserCanReadWorkspace`). Administrators met `ManageAllPrivateWorkspaces` kunnen hem beheren (instellingen, verwijderen), maar niet lezen of bewerken.
  - Neos 9: de eigenaar heeft alle rechten. Een administrator zonder expliciete rol krijgt alleen *manage*, niet lezen of schrijven (`ContentRepositoryAuthorizationService::getWorkspacePermissions`). Dat geldt in Neos 9 ook voor persoonlijke workspaces.
  - De AI-workspace is dus voor anderen net zo afgeschermd als de persoonlijke workspace. Het enige verschil is dat een administrator in Neos 8 hem kan beheren, en dat is handig om hem op te ruimen als iemand vertrekt.
- **Conflicten met handwerk:** wijzigen de redacteur (persoonlijke workspace) en de AI (AI-workspace) dezelfde node, dan wint bij het publiceren wie het laatst publiceert. In Neos 9 komt dat bij de tweede publicatie als conflict naar boven, en dan geldt het rebase-gedrag van §5.3. De beschrijving van `neos_publish_changes` noemt dit risico.
- De gedeelde `mcp`-workspace van ontwikkelaarstoegang blijft ongewijzigd bestaan.

### 5.4 Authenticatie en autorisatie per request

- Er komt een nieuwe Flow-authenticatieprovider `UpAssist.Neos.Mcp:EditorAccess` met `BearerToken`, alleen voor het request pattern van de MCP-endpoint-controller. De bestaande `UpAssist.Neos.Mcp:ApiToken` blijft alleen op de REST-controllers, en het `X-MCP-Token`-gedrag blijft daar hetzelfde.
- De provider valideert de access token met de `ResourceServer` van league (JWT-handtekening, verloopdatum) en controleert in de database of de token niet is ingetrokken. Daarna laadt hij het Neos-**account** uit `sub` (het account van de provider `Neos.Neos:Backend`) en authenticeert dat account. Vanaf dat moment gelden de normale Flow- en Neos-policies:
  - Neos 8: node-privileges (`EditNodePrivilege`, `CreateNodePrivilege`, `RemoveNodePrivilege`, …) via AOP op de node-API.
  - Neos 9: de workspace-rechten en de node-privileges van Neos via de ContentRepository-authorisatie. De service-laag mag voor redacteurtoegang nergens `withoutAuthorizationChecks` gebruiken (het bestaande gebruik in `PreviewTokenMiddleware` is alleen voor previews en blijft).
- De `AuthorizationMiddleware` van de SDK krijgt een eigen `AuthorizationTokenValidatorInterface`-implementatie die dezelfde validatie doet. Zo stuurt hij correcte `401`- en `403`-challenges met `resource_metadata`. Claude reageert alleen op een `401` met `WWW-Authenticate`, niet op een `200`.
- Nieuwe privilege target `UpAssist.Neos.Mcp:EditorAccess` (op de MCP-endpoint-controller en de authorize-action), plus een rol **`UpAssist.Neos.Mcp:EditorAccess`** die deze privilege krijgt. Standaard krijgt geen enkele Neos-rol hem. De integrator kent de rol toe aan specifieke gebruikers (`./flow user:addrole`) of laat in een site-policy een eigen rol hem erven. Een gebruiker zonder deze rol krijgt op het toestemmingsscherm een nette melding en geen token.
- Scopes: `neos:read` en `neos:write`, en `neos:publish` voor `neos_publish_changes`. Dat gaat via de `ScopePolicy` van de SDK, per tool. Op het toestemmingsscherm staan ze als gewone zinnen. Standaard worden ze allemaal gevraagd. De rol van de gebruiker blijft de echte grens: een scope voegt nooit rechten toe.

### 5.5 Authorization server (league/oauth2-server)

- Grants: `authorization_code` met verplichte PKCE `S256`, en `refresh_token` met rotatie (de nieuwe refresh token komt in dezelfde response die de oude ongeldig maakt). Er is geen client secret: clients zijn publiek, met `token_endpoint_auth_methods_supported: ["none"]`.
- Clientregistratie via **Client ID Metadata Documents (CIMD)**. Dat is wat Claude aanbeveelt ("Use Claude's published identity"), en Dynamic Client Registration is deprecated in de spec van 2026-07-28. De metadata van de AS adverteert `client_id_metadata_document_supported: true`. Een `client_id` is dan een https-URL. De server haalt dat document op en valideert `redirect_uris` tegen een allowlist:
  - `https://claude.ai/api/mcp/auth_callback` (claude.ai, Desktop, mobile)
  - loopback `http://localhost/callback` en `http://127.0.0.1/callback` **met willekeurige poort** (Claude Code)
  - CIMD-URL's worden alleen opgehaald van hosts in `editorAccess.oauth.allowedClientMetadataHosts` (standaard `claude.ai`). Dat gaat alleen over https, met een timeout en een maximale grootte, en het resultaat wordt gecachet. Andere `client_id`'s worden geweigerd.
  - DCR wordt **niet** aangeboden. Claude gebruikt CIMD zodra de metadata dat adverteert.
- Het authorize-endpoint werkt zo. Is de gebruiker niet ingelogd in de Neos-backend, dan gaat hij naar de normale Neos-login en daarna terug naar de authorize-URL met dezelfde parameters. Daarna volgt een **toestemmingsscherm** in de huisstijl van de Neos-backend: "Claude wil namens jou (naam) werken op site X: content lezen, wijzigen in je eigen workspace, en publiceren als je daarom vraagt. [Toestaan] [Weigeren]". De `iss`-parameter (RFC 9207) gaat mee in de authorization response.
- Tokens: JWT access tokens van league, ondertekend met een RSA-sleutelpaar. Ze zijn 1 uur geldig, de refresh token 30 dagen (instelbaar). Sleutels worden gegenereerd met `./flow mcp:generateKeys` en staan buiten de webroot (`Data/Persistent/UpAssist.Neos.Mcp/` met bestandsrechten `0600`, of via `%env:…%`). Opslag: Doctrine-entities voor authorization codes, access tokens (alleen id, account, client, scopes, verloop, ingetrokken) en refresh tokens. In beide lijnen zijn dat dezelfde entities, met migraties voor MySQL/MariaDB en PostgreSQL.
- Claude ververst tokens zelf, reactief bij een `401` en proactief tot 5 minuten voor het verlopen. Een ongeldige refresh token geeft `invalid_grant`. Token- en discovery-endpoints moeten binnen 10 seconden antwoorden.

### 5.6 Backendmodule "AI-assistent"

Een Neos-backendmodule (submodule onder "Gebruikersbeheer" of onder het persoonlijke menu, keuze voor de bouwer). Voor iedereen met de rol `EditorAccess`:
- de connector-URL met een kopieerknop, en drie stappen uitleg per Claude-product (claude.ai/Desktop: Customize → Connectors → Add custom connector; Claude Code: `claude mcp add --transport http …`);
- een opmerking voor Team- en Enterprise-accounts van Claude: daar moet een Owner de connector eerst voor de organisatie toevoegen;
- de eigen verbonden clients (client, sinds, laatst gebruikt) met een knop "Intrekken".

Voor administrators daarnaast: alle verbindingen van alle gebruikers, met intrekken. De teksten staan in XLIFF (Engels en Nederlands). Omdat de uitleg in de geïnstalleerde package zit, klopt hij altijd met de versie die op de site draait.

### 5.7 Settings (nieuw)

```yaml
UpAssist:
  Neos:
    Mcp:
      editorAccess:
        enabled: false                      # standaard uit; ontwikkelaarstoegang staat los hiervan
        resourceUrl: ''                     # verplicht als enabled, bv. 'https://www.rwv.nl/neos/mcp/server'
        tools:
          entityCrud: false
        oauth:
          accessTokenTtl: 3600
          refreshTokenTtl: 2592000
          allowedClientMetadataHosts: ['claude.ai']
          allowedRedirectUris: ['https://claude.ai/api/mcp/auth_callback']
          allowLoopbackRedirects: true
          privateKey: '%env:NEOS_MCP_OAUTH_PRIVATE_KEY%'   # of pad; keuze voor de bouwer
          publicKey: '%env:NEOS_MCP_OAUTH_PUBLIC_KEY%'
          encryptionKey: '%env:NEOS_MCP_OAUTH_ENCRYPTION_KEY%'
```

Als `enabled: true` is gezet maar `resourceUrl` of de sleutels ontbreken, geeft het endpoint een duidelijke `503`-melding en logt het wat er mist. Het geeft geen half werkende OAuth.

### 5.8 Server en hosting (onderdeel van de installatie-instructies)

- **De `Authorization`-header moet tot PHP komen.** Op Plesk/nginx met PHP-FPM verdwijnt die nu, en daarom bestaat de `X-MCP-Token`-fallback. Claude stuurt alleen `Authorization`. Voor nginx: `fastcgi_param HTTP_AUTHORIZATION $http_authorization;`. Voor Apache: `CGIPassAuth On` of `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`. De README krijgt een check: `./flow mcp:checkEditorAccess <url>` doet een request met een test-header en meldt of die aankomt.
- **Firewall/WAF:** claude.ai en Desktop verbinden vanuit de cloud van Anthropic, uitgaand vanaf `160.79.104.0/21` en `153.61.208.0/20` (volgens de IP-pagina van Anthropic). Op de Nash-VPS van rwv.nl blokkeert Imunify verdacht verkeer al eens (zie LEARNINGS van rwv.nl). Laat deze ranges vrijgeven door de hoster (dat vraagt root) voordat je gaat testen.
- HTTPS op poort 443. `resourceUrl` exact zo als in de connector wordt ingevoerd.
- **Multi-site** (keuze Claude): één connector-URL per installatie, op het domein van `resourceUrl`. Daar staan de issuer, de `/.well-known`-documenten en het toestemmingsscherm. Redacteuren van een andere site loggen in op dat domein, net zoals ze in de Neos-backend op elk domein van de installatie kunnen inloggen. De tools houden de `site`-parameter, zoals nu. Het toestemmingsscherm noemt de sites waar de gebruiker rechten heeft. Een URL per domein valt buiten 1.4/2.6. `resourceUrl` blijft daarom een string. Wordt het later een map, dan komt er een nieuwe key bij, zodat de bestaande blijft werken.

### 5.9 Code-indeling over de twee lijnen

- Wat niet van de Neos-versie afhangt, staat onder `Classes/EditorAccess/` en is in `1.x` en `main` **identiek**: de SDK-adapter, de OAuth-server, de repositories en entities van league, de CIMD-resolver, de token-validator, de authenticatieprovider, de controllers voor authorize/token/metadata/endpoint, de backendmodule, de templates en de vertalingen. Een CI-job vergelijkt die mappen tussen de twee branches en faalt bij verschil, tenzij een bestand in een expliciete uitzonderingslijst staat.
- Wat per lijn verschilt: de services die de content-operaties doen (Neos 8 `Context`/`NodeInterface`, Neos 9 commands en subgraphs), en het aanmaken en vinden van de AI-workspace met eigenaar (Neos 8: `Workspace` met `setOwner()`, Neos 9: de `WorkspaceService` met workspace-metadata en eigenaar).
- Tool-pariteit: een test in beide branches vraagt `tools/list` op en vergelijkt namen en input-schema's met een fixture die uit `neos-mcp-client` wordt gegenereerd (`npm run export-tools` in de client, nieuw). Zo merk je het als de stdio-client en redacteurtoegang uit elkaar gaan lopen.

### 5.10 Versies en communicatie

- **1.4.0** (1.x, Neos 8) en **2.6.0** (main, Neos 9) verschijnen tegelijk, met dezelfde changelogtekst onder de kop "Editor access". Minor releases: redacteurtoegang staat standaard uit en ontwikkelaarstoegang verandert niet.
- `composer.json` krijgt `"php": "^8.2"` (eis van `mcp/sdk`), plus `mcp/sdk: 0.10.*` en `league/oauth2-server`. De README op 1.x gaat van "PHP 8.1+" naar "PHP 8.2+".
- **Pariteitsregel:** een functie is pas af als ze in beide branches zit. De PR-template krijgt een vinkje "Ook in `1.x` / `main`, of bewust niet (reden)".
- **README** (beide branches) begint met "Welke toegang heb je nodig?" met de tabel uit §3. Daarna volgen een sectie per toegangsvorm, en de compatibiliteitstabel met een kolom "Editor access" (1.4+ / 2.6+).
- **README van `neos-mcp-client`** zegt bovenaan: "Alleen voor ontwikkelaarstoegang. Redacteuren hebben dit niet nodig: zie Editor access in de bridge."
- **Per klant:** in de OS.md van de klant staan de lijn, de versie, of redacteurtoegang aan staat, en welke gebruikers de rol hebben.
- Redacteuren zien nooit versienummers. Zij krijgen de backendmodule, en per klant een korte Nederlandse handleiding van één pagina.

### 5.11 Testen

- Unit- en functionele tests (Flow testing framework) in beide branches: de OAuth-flow (authorize zonder login → login → toestemming → code → token → refresh met rotatie → intrekken), CIMD-validatie (toegestane en geweigerde hosts en redirect-URI's, loopback met willekeurige poort), het weigeren van gebruikers zonder de rol, tool-calls die een node-privilege missen (moeten falen), en de AI-workspace: wordt aangemaakt, is privé (een andere redacteur en een administrator kunnen hem niet lezen), en publiceren neemt de persoonlijke workspace niet mee.
- Tool-pariteitstest (§5.9).
- Handmatig lokaal: Claude Code tegen de dev-installs via `*.localhost` (OAuth met loopback). claude.ai kan niet bij localhost.
- Handmatig op een publieke https-omgeving: een staging van rwv.nl (of een tijdelijke testsite) met claude.ai als custom connector, nadat de firewall is vrijgegeven.
- De bestaande tests van ontwikkelaarstoegang blijven ongewijzigd slagen. De REST-responses na de refactor van de service-laag zijn byte-gelijk aan de huidige (snapshot-tests voor de refactor toevoegen).

## 6. Uitrol rwv.nl

1. `composer require upassist/neos-mcp:^1.4` (met de update-regel: in een eigen commit), en migraties draaien.
2. Sleutels genereren en in `shared/.env` op de server zetten. `editorAccess.enabled` en `resourceUrl` in `Settings.Production.yaml`.
3. Hoster (Savvii/Nash): de `Authorization`-header doorgeven, en Anthropic-IP's vrijgeven in Imunify/firewall. Controleren met `mcp:checkEditorAccess`.
4. De rol `UpAssist.Neos.Mcp:EditorAccess` toekennen aan de gekozen redacteuren.
5. Testen op staging met Claude Code en daarna claude.ai, dan productie.
6. Handleiding van één pagina naar de redacteuren, en de OS.md van rwv.nl bijwerken.

## 7. Open punten

- **Welk Claude-abonnement hebben de redacteuren van rwv.nl?** Bij Team of Enterprise moet een Owner de connector eerst voor de organisatie toevoegen. Bij Pro, Max of Free doen ze het zelf (Free: maximaal één custom connector). Dit verandert niets aan de code, wel aan de handleiding en de uitrol.
- **Welke redacteuren van rwv.nl krijgen toegang?**

## 8. Aan de bouwer gelaten

- Waar de backendmodule precies in het menu hangt, en de exacte vormgeving van het toestemmingsscherm (binnen de huisstijl van de Neos-backend).
- Sleutels als bestand of als env-waarde, zolang ze buiten de webroot staan.
- De cache-backend voor sessies van de SDK (file is de standaard, Redis mag als dat er is).
- De verdeling van de refactor van `McpBridgeController` in services, zolang de REST-responses gelijk blijven.
- Of league 8.5 of 9.x wordt gebruikt. De dry-run koos 8.5.5. Ga na waarom 9.x niet werd gekozen (waarschijnlijk een PSR- of `lcobucci/jwt`-constraint van Flow), en kies de nieuwste die in beide lijnen past.
- De exacte CIMD-URL die claude.ai gebruikt ("Claude's published identity"). Claude Code gebruikt `https://claude.ai/oauth/claude-code-client-metadata`. Met de host-allowlist `claude.ai` werken beide, maar dit moet in de praktijk bevestigd worden.

## 9. Bronnen

- `mcp/sdk` v0.10.0: `docs/run/authorization.md`, `docs/run/framework-integration.md`, `adr/0001`, `adr/0002`
- Claude-connectors: https://claude.com/docs/connectors/building/authentication.md, https://support.claude.com/en/articles/11175166-getting-started-with-custom-connectors-using-remote-mcp, https://platform.claude.com/docs/en/api/ip-addresses
- Huidige bridge: `Classes/Controller/McpBridgeController.php`, `Classes/Security/Authentication/Provider/ApiTokenProvider.php`, `Configuration/Policy.yaml` (beide branches)
