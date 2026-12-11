# Changelog

All notable changes to this project will be documented in this file. See [standard-version](https://github.com/conventional-changelog/standard-version) for commit guidelines.

### [2.6.4](https://github.com/UpAssist/neos-mcp/compare/2.6.3...2.6.4) (2026-12-11)


### Bug Fixes

* **editor-access:** calmer and clearer layout of the AI assistant module ([226d19e](https://github.com/UpAssist/neos-mcp/commit/226d19e96849af6660fcedcb7b381e266f4f5113))

### [2.6.3](https://github.com/UpAssist/neos-mcp/compare/2.6.2...2.6.3) (2026-12-11)


### Bug Fixes

* **editor-access:** load the node type translations too, and keep the module label when a site overrides autoInclude ([7e61324](https://github.com/UpAssist/neos-mcp/commit/7e61324d83eade632a095858b4fb36f2247712e8))

### [2.6.2](https://github.com/UpAssist/neos-mcp/compare/2.6.1...2.6.2) (2026-12-03)


### Bug Fixes

* **editor-access:** module label translated in the Neos UI menu (autoInclude EditorAccess) ([50dd3ef](https://github.com/UpAssist/neos-mcp/commit/50dd3ef735452340eadc3c246856f49bdbe6ea10))

### [2.6.1](https://github.com/UpAssist/neos-mcp/compare/2.6.0...2.6.1) (2026-12-01)


### Features

* **editor-access:** German translation of the module, consent pages and assistant instructions ([010790a](https://github.com/UpAssist/neos-mcp/commit/010790a6a3c92bb0aeca2429aaecf0e84c3d6647))


### Bug Fixes

* **editor-access:** module steps follow Claude's current menus (Plugins → Add → Add custom connector → Continue) ([3052f78](https://github.com/UpAssist/neos-mcp/commit/3052f783405e0e6b6a257470d476c08565325f45))

## [2.6.0](https://github.com/UpAssist/neos-mcp/compare/2.5.2...2.6.0) (2026-12-01)

### Features

* **Editor access**: editors connect Claude (claude.ai, Claude Desktop, Claude Code) to Neos with their own account, through the remote MCP endpoint `/neos/mcp/server` (OAuth 2.1 with PKCE, Neos login and consent). The assistant acts with the roles of that user, in a private AI workspace `mcp-<hash>` per user; nothing is published unless the editor asks for it. Off by default (`UpAssist.Neos.Mcp.editorAccess.enabled: false`); Developer access (REST API, `NEOS_MCP_BRIDGE_TOKEN`, the stdio client) is unchanged.
* role `UpAssist.Neos.Mcp:EditorAccess` and backend module "AI-assistent" (Beheer) with the connector URL, instructions, own connections and revoke; administrators see and revoke all connections
* `./flow mcp:generateKeys` generates the OAuth keys, `./flow mcp:checkEditorAccess --url=<base>` checks the server setup (header, metadata, port, challenge)
* new requirements: `mcp/sdk` `0.10.*`, `league/oauth2-server` `^8.5` (PHP stays `^8.2`); run `./flow doctrine:migrate` (OAuth token tables and the AI workspace records)
* CI job "Editor access parity": the shared files of Editor access must be identical on `main` and `1.x`
* `./flow mcp:checkEditorAccess` also calls the endpoint as `Claude-User` and the metadata as `python-httpx`, and reports a CDN or firewall (Cloudflare's bot protection, for one) that blocks Claude before Neos; README: allow both user agents and the Anthropic IP ranges in a CDN

Neos 9 only:

* `neos_sync_workspace` (scope `neos:write`) rebases the AI workspace onto `live`; without `force` a conflict changes nothing and lists the conflicting nodes
* the AI workspace is a shared workspace with one role assignment, *Manager* for the user; Editor access records every AI workspace it creates (table `upassist_neos_mcp_aiworkspace`, bound to its `WorkspaceWasCreated` event) and never adopts a workspace of that name that it did not create for this user (`409`, warning in the system log); a missing or incomplete records table answers `503` ("run the database migrations")
* a catch-up hook on the content graph projection removes the record together with the workspace (content repositories with preset `default`)
* `mcp:checkEditorAccess` also checks the table `upassist_neos_mcp_aiworkspace`
* the editor reviews the AI changes under Management → Workspaces (the review button is *Controleer* in the Neos 9 Dutch UI)

### Bug Fixes

Developer access (REST API): client errors no longer answer `500`, and every error of the bridge has a JSON `{"error": …}` body. The messages stay the same.

* writes (`createContentNode`, `createDocumentNode`, `createNodeVariant`, `deleteNode`, `moveNode`, `updateNodeProperty`) to a workspace that does not exist answer `400` "Workspace '…' does not exist. Call setupWorkspace first.", like the reads (before: `500`, for `createNodeVariant` and `deleteNode` a Flow exception page)
* `400` for invalid input: an unknown node type or property, an invalid date, a value that is not a number for an `integer` property, a link object without `href`, a reference value that is not accepted; publishing `live` answers `400` (before: a Flow exception page)
* `404` for a target that does not exist: a reference or `node://` link target, an asset, a sibling or move target
* `409` for structure and constraint violations: the node type constraints of the (new) parent, a node name that is taken, moving a node into itself or below itself
* `createContentNode` below a parent that only exists in the requested `dimensions` through a dimension fallback answers `409`, like `createDocumentNode`, `updateNodeProperty` and `moveNode` (and as on Neos 8); `deleteNode` keeps removing such a node from the requested dimension only, as Neos 9 does
* `updateNodeProperty` (and the properties of `createContentNode`/`createDocumentNode`) stores a numeric string for an `integer` property as an integer (`"5"` → `5`) and for a `float` property as a float, and clears an image/asset property with an empty value (`""` or `null`); both failed with a `500`
* `publishChanges` without pending changes answers `200` with `"publishedNodes": 0` (before: a Flow exception page with `500`)
* the entity endpoints (`/neos/mcp/entity/…`) accept the token in the `X-MCP-Token` header too, like the bridge (one shared check)

### Changes that can affect existing sites

* The `nodeMutated` signal moved from `McpBridgeController::nodeMutated` to `ContentWriteService::nodeMutated` (same arguments): every write, through the REST API or Editor access, now goes through `ContentWriteService`. A site that connects its own slot to the old signal must connect it to `UpAssist\Neos\Mcp\Service\Content\ContentWriteService`, `nodeMutated` instead.
* `composer.json` now requires `ext-curl` and `ext-openssl`.

### Known limitations

* Flow's session lock is a file lock on one machine: with several web servers the consent step needs sticky sessions or a shared session/lock backend.
* The `invalid_grant` mapping depends on the hint strings of `league/oauth2-server`; re-run `TokenFlowTest` after upgrading it.
* Editor access works only on the sites of the default site's content repository; the catch-up hook that removes AI workspace records is registered for the preset `default` only (a content repository with another preset keeps stale records, which are never used: the record is bound to the creation event).
* The functional tests need a MySQL/MariaDB test database (the Neos 9 content repository does not run on SQLite). The full suite ran on Neos 9.2 (MariaDB 11.6). On Neos 9.0 and 9.1 the unit tests, `./flow doctrine:migrate`, `./flow doctrine:validate` and `./flow mcp:checkEditorAccess` ran; the functional tests have not run there.
* The MySQL migrations were applied with `./flow doctrine:migrate` on the Neos 9.0, 9.1 and 9.2 dev installs (MariaDB 11.6). The PostgreSQL migrations are hand-written and have not been run, so neither has the savepoint path of the catch-up hook on PostgreSQL.

### [2.5.2](https://github.com/UpAssist/neos-mcp/compare/2.5.1...2.5.2) (2026-11-30)


### Bug Fixes

* issue and honour preview links for the MCP workspace only ([5619ddf](https://github.com/UpAssist/neos-mcp/commit/5619ddfe39686dbad5ccace9751446fb50864f82))

### [2.5.1](https://github.com/UpAssist/neos-mcp/compare/2.5.0...2.5.1) (2026-11-30)


### Bug Fixes

* preview token grants reading its workspace only, not all authorization ([5dfa4c2](https://github.com/UpAssist/neos-mcp/commit/5dfa4c23c41ddea10fca7c0fbe1804199767a680))

## [2.5.0](https://github.com/UpAssist/neos-mcp/compare/2.4.0...2.5.0) (2026-11-12)


### Features

* expose references when reading nodes and node types ([162968a](https://github.com/UpAssist/neos-mcp/commit/162968a2f44d4436c65ec17235fcac9bc79fc598))
* validate reference targets against targetNodeTypes ([c5351fc](https://github.com/UpAssist/neos-mcp/commit/c5351fc8ad64855dc6b5caaaef8eac027b4494d1))


### Bug Fixes

* serialize only the references that are described ([9af2cfc](https://github.com/UpAssist/neos-mcp/commit/9af2cfc002ec1b332276f53c923c7349647a969d))

## [2.4.0](https://github.com/UpAssist/neos-mcp/compare/2.3.0...2.4.0) (2026-11-02)


### Features

* content dimensions per request, guarded writes and createNodeVariant ([#10](https://github.com/UpAssist/neos-mcp/issues/10)) ([c2dc448](https://github.com/UpAssist/neos-mcp/commit/c2dc44878a2dab0dbaf0d616a5c7afc533e2486a))
* dimension-aware preview URL, pending changes and publishing ([#10](https://github.com/UpAssist/neos-mcp/issues/10)) ([9069376](https://github.com/UpAssist/neos-mcp/commit/9069376f7dfc6080bd455dfa51ad2b13c4ee5eab))


### Bug Fixes

* multi-dimension robustness, DimensionSelection class, tests and docs ([#10](https://github.com/UpAssist/neos-mcp/issues/10)) ([f5bcfd5](https://github.com/UpAssist/neos-mcp/commit/f5bcfd5cf56957d0a84f967376fd2f8f86e2e51c))

## [2.3.0](https://github.com/UpAssist/neos-mcp/compare/2.2.0...2.3.0) (2026-10-13)


### Features

* support multi-site Neos instances ([#9](https://github.com/UpAssist/neos-mcp/issues/9)) ([fd3c3ce](https://github.com/UpAssist/neos-mcp/commit/fd3c3ceca4c88e30a31dec1f00542102ece4442b))

## [2.2.0](https://github.com/UpAssist/neos-mcp/compare/2.1.0...2.2.0) (2026-10-12)


### Features

* support Neos\Neos\Domain\Link\Link properties ([#8](https://github.com/UpAssist/neos-mcp/issues/8)) ([0190ce1](https://github.com/UpAssist/neos-mcp/commit/0190ce1ef9bbb52f7c6305ea86bcab04c8d3dc06))


### Bug Fixes

* set references on Neos 9 by reading the references configuration ([ceb017c](https://github.com/UpAssist/neos-mcp/commit/ceb017c944be2b610351fa80c636fca019cccf8b))

## [2.1.0](https://github.com/UpAssist/neos-mcp/compare/2.0.8...2.1.0) (2026-10-08)


### Features

* add uploadAsset endpoint for uploading files to the Media Manager ([c86ddfb](https://github.com/UpAssist/neos-mcp/commit/c86ddfb470726de69188df772a09f2e1635d381c))


### Bug Fixes

* **listAssets:** apply the tag filter in the query so total, limit and offset match the filtered set ([daec3c4](https://github.com/UpAssist/neos-mcp/commit/daec3c49a17ef0d23f30fe52dcc3b0c259b4bf4b))

### [2.0.8](https://github.com/UpAssist/neos-mcp/compare/2.0.7...2.0.8) (2026-09-21)


### Bug Fixes

* use site's default dimension space point instead of assuming dimensionless sites ([345526a](https://github.com/UpAssist/neos-mcp/commit/345526ae37d969f8d5ea81e8cd8ebdc48b424eac)), closes [#3](https://github.com/UpAssist/neos-mcp/issues/3)

### [2.0.7](https://github.com/UpAssist/neos-mcp/compare/2.0.6...2.0.7) (2026-08-13)


### Bug Fixes

* resolve property values on node create, not just update ([a43032a](https://github.com/UpAssist/neos-mcp/commit/a43032a6855c3ba770798ec2a765581017f2ac6b))

### [2.0.6](https://github.com/UpAssist/neos-mcp/compare/2.0.5...2.0.6) (2026-07-15)


### Bug Fixes

* guard asset property serialization against non-object values ([cf58860](https://github.com/UpAssist/neos-mcp/commit/cf588608eca208a65035e4727cf4bcb70816e87e))

## [2.0.5](https://github.com/UpAssist/neos-mcp/compare/2.0.4...2.0.5) (2026-06-04)

### Bug Fixes

- Remove MCP controllers from `Neos.Neos:Backend` requestPatterns — the WebRedirect entryPoint was intercepting Bearer token API calls and redirecting to `/neos/login`
- Add `X-MCP-Token` header fallback in `checkAuth()` and `ApiTokenProvider` for servers where nginx/PHP-FPM strips the `Authorization` header before PHP sees it

### [2.0.3](https://github.com/UpAssist/neos-mcp/compare/2.0.2...2.0.3) (2026-04-23)


### Bug Fixes

- render mcp preview for anonymous token holders ([88a2dee](https://github.com/UpAssist/neos-mcp/commit/88a2dee9c428390bfcfb34583c5561c933fc4579)), closes [#1430218623](https://github.com/UpAssist/neos-mcp/issues/1430218623)

## 2.0.2 (2026-04-09)


### Bug Fixes

- remove `neos/content-repository-registry` from composer require — it is bundled with `neos/neos` and not available as a standalone package

## 2.0.1 (2026-04-09)


### Bug Fixes

- expose nested ContentCollections (e.g. Columns → Column) in getPageContent response so their nodeAggregateId is discoverable
- wrap mutation actions (createContentNode, createDocumentNode, moveNode, updateNodeProperty) in try/catch to return structured JSON errors instead of HTML 500 pages

### Documentation

- clarify v1.x (neos-8 branch) vs v2.x (main) version requirements in README

## 0.2.0 (2026-03-25)


### Features

- add getDocumentProperties endpoint and refactor collectDocumentNodes ([9c36f41](https://github.com/UpAssist/neos-mcp/commit/9c36f417c485d246cedca051081afd6f233fdb56))
- initial Neos MCP bridge package ([ff82834](https://github.com/UpAssist/neos-mcp/commit/ff82834ac93f13bf8d665052b009eea4320b40ef))
