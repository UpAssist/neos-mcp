# Changelog

All notable changes to this project will be documented in this file. See [standard-version](https://github.com/conventional-changelog/standard-version) for commit guidelines.

### [1.4.5](https://github.com/UpAssist/neos-mcp/compare/1.4.4...1.4.5) (2026-12-11)


### Bug Fixes

* **editor-access:** calmer and clearer layout of the AI assistant module ([c06bc7d](https://github.com/UpAssist/neos-mcp/commit/c06bc7d048091dc4bf3ab636b336b1e5cfe7fdae))

### [1.4.4](https://github.com/UpAssist/neos-mcp/compare/1.4.3...1.4.4) (2026-12-11)


### Bug Fixes

* **editor-access:** load the node type translations too, and keep the module label when a site overrides autoInclude ([30a4d9a](https://github.com/UpAssist/neos-mcp/commit/30a4d9a83830047a5b920a89fb7783dab5ef5414))

### [1.4.3](https://github.com/UpAssist/neos-mcp/compare/1.4.2...1.4.3) (2026-12-09)


### Bug Fixes

* **publish:** flush the content cache of every published node ([94a990e](https://github.com/UpAssist/neos-mcp/commit/94a990eb88b600dd518c825c6f5d0079603d53d2))

### [1.4.2](https://github.com/UpAssist/neos-mcp/compare/1.4.1...1.4.2) (2026-12-03)


### Bug Fixes

* **editor-access:** module label translated in the Neos UI menu (autoInclude EditorAccess) ([3602b99](https://github.com/UpAssist/neos-mcp/commit/3602b995fbd1fbba309636fa989118cccfdecd76))

### [1.4.1](https://github.com/UpAssist/neos-mcp/compare/1.4.0...1.4.1) (2026-12-01)


### Features

* **editor-access:** German translation of the module, consent pages and assistant instructions ([a501b20](https://github.com/UpAssist/neos-mcp/commit/a501b2013f1d300785e48d657974ee7a91e9c1d5))


### Bug Fixes

* **editor-access:** module steps follow Claude's current menus (Plugins → Add → Add custom connector → Continue) ([100ec29](https://github.com/UpAssist/neos-mcp/commit/100ec29035ae555ed776a4bf46156b7319bc8d0d))

## [1.4.0](https://github.com/UpAssist/neos-mcp/compare/1.3.4...1.4.0) (2026-12-01)

### Features

* **Editor access**: editors connect Claude (claude.ai, Claude Desktop, Claude Code) to Neos with their own account, through the remote MCP endpoint `/neos/mcp/server` (OAuth 2.1 with PKCE, Neos login and consent). The assistant acts with the roles of that user, in a private AI workspace `mcp-<hash>` per user; nothing is published unless the editor asks for it. Off by default (`UpAssist.Neos.Mcp.editorAccess.enabled: false`); Developer access (REST API, `NEOS_MCP_BRIDGE_TOKEN`, the stdio client) is unchanged.
* role `UpAssist.Neos.Mcp:EditorAccess` and backend module "AI-assistent" (Beheer) with the connector URL, instructions, own connections and revoke; administrators see and revoke all connections
* `./flow mcp:generateKeys` generates the OAuth keys, `./flow mcp:checkEditorAccess --url=<base>` checks the server setup (header, metadata, port, challenge)
* new requirements: PHP `^8.2`, `mcp/sdk` `0.10.*`, `league/oauth2-server` `^8.5`; run `./flow doctrine:migrate` (OAuth token tables)
* CI runs on PHP 8.2; pull request template with the 1.x / main parity check
* CI job "Editor access parity": the shared files of Editor access must be identical on `main` and `1.x`
* `./flow mcp:checkEditorAccess` also calls the endpoint as `Claude-User` and the metadata as `python-httpx`, and reports a CDN or firewall (Cloudflare's bot protection, for one) that blocks Claude before Neos; README: allow both user agents and the Anthropic IP ranges in a CDN

### Bug Fixes

* the entity endpoints (`/neos/mcp/entity/...`) accept the token in the `X-MCP-Token` header too, like the other REST endpoints (for servers that strip `Authorization`)

### Changes that can affect existing sites

* The `nodeMutated` signal moved from `McpBridgeController::nodeMutated` to `ContentWriteService::nodeMutated` (same arguments): every write, through the REST API or Editor access, now goes through `ContentWriteService`. A site that connects its own slot to the old signal must connect it to `UpAssist\Neos\Mcp\Service\Content\ContentWriteService`, `nodeMutated` instead.
* `composer.json` now requires `ext-curl` and `ext-openssl`.

### Known limitations

* Flow's session lock is a file lock on one machine: with several web servers the consent step needs sticky sessions or a shared session/lock backend.

* The functional tests run on Flow's in-memory SQLite. The MySQL migrations were applied with `./flow doctrine:migrate` on the Neos 8 dev install (MariaDB/MySQL). The PostgreSQL migrations are hand-written and have not been run.
* The `invalid_grant` mapping depends on the hint strings of `league/oauth2-server`; re-run `TokenFlowTest` after upgrading it.

### [1.3.4](https://github.com/UpAssist/neos-mcp/compare/1.3.3...1.3.4) (2026-11-30)


### Bug Fixes

* preview links work for visitors who are not logged in on Neos 8 ([0c39b98](https://github.com/UpAssist/neos-mcp/commit/0c39b98cd3f04e4d12e833b310f2e42cb6890b01))

### [1.3.3](https://github.com/UpAssist/neos-mcp/compare/1.3.2...1.3.3) (2026-11-30)


### Bug Fixes

* preview links for the MCP workspace only, on safe requests only ([d69c9d4](https://github.com/UpAssist/neos-mcp/commit/d69c9d481f3a6dcef1fedaa3b36375403b9148d2))

### [1.3.2](https://github.com/UpAssist/neos-mcp/compare/1.3.1...1.3.2) (2026-11-23)


### Bug Fixes

* accept node identifiers and context paths in every node argument; `get_page_content` with a node identifier gave a 500, `create_content_node` refused the context path from `list_pages` ([918d878](https://github.com/UpAssist/neos-mcp/commit/918d878))
* flush the content cache when publishing through the bridge, by using the Neos PublishingService like `./flow workspace:publish` ([918d878](https://github.com/UpAssist/neos-mcp/commit/918d878))

### [1.3.1](https://github.com/UpAssist/neos-mcp/compare/1.3.0...1.3.1) (2026-11-20)


### Bug Fixes

* check node type constraints when creating and moving nodes (neos-8) ([#12](https://github.com/UpAssist/neos-mcp/issues/12)) ([706a98d](https://github.com/UpAssist/neos-mcp/commit/706a98dd8defda762540a454781034445038c442))
* check the dimensions of the sibling in createDocumentNode ([f4aaa0d](https://github.com/UpAssist/neos-mcp/commit/f4aaa0df0e5d2a16d3f9dea188b6c565f761260d))
* require neos/neos and neos/flow ^8.3 instead of * ([75e1f05](https://github.com/UpAssist/neos-mcp/commit/75e1f05600cbb234a9aed313268eafa3a2e745f9))

## [1.3.0](https://github.com/UpAssist/neos-mcp/compare/1.2.0...1.3.0) (2026-11-02)


### Features

* dimension-aware preview URL, pending changes and publishing; accept context paths in reads ([#10](https://github.com/UpAssist/neos-mcp/issues/10)) ([63243a3](https://github.com/UpAssist/neos-mcp/commit/63243a3fb647c6bb570520f89c47467127b47884))
* guard dimension-aware writes and add createNodeVariant ([#10](https://github.com/UpAssist/neos-mcp/issues/10)) ([b10211e](https://github.com/UpAssist/neos-mcp/commit/b10211e34f0e6b0ba7412b5eb2e32a446e5834f5))
* select content dimensions per request on read endpoints ([#10](https://github.com/UpAssist/neos-mcp/issues/10)) ([712bbd9](https://github.com/UpAssist/neos-mcp/commit/712bbd9976efd69063cabd01f579c7109a90c1ed))

## [1.2.0](https://github.com/UpAssist/neos-mcp/compare/1.1.0...1.2.0) (2026-10-13)


### Features

* support multi-site Neos instances (port of [#9](https://github.com/UpAssist/neos-mcp/issues/9) to neos-8) ([299451d](https://github.com/UpAssist/neos-mcp/commit/299451d7a061393f84b0c4c1410b9cda2531b5f1))

## [1.1.0](https://github.com/UpAssist/neos-mcp/compare/1.0.3...1.1.0) (2026-10-08)


### Features

* add uploadAsset endpoint for uploading files to the Media Manager (port of [#5](https://github.com/UpAssist/neos-mcp/issues/5) to neos-8) ([d300a5e](https://github.com/UpAssist/neos-mcp/commit/d300a5ef584893a5cffd9d12afe3ad99bfc8107b))


### Bug Fixes

* **listAssets:** apply the tag filter in the query so total, limit and offset match the filtered set ([38e3d66](https://github.com/UpAssist/neos-mcp/commit/38e3d66a67b8701047f1b3757674253a9f9a8a10))

### [1.0.3](https://github.com/UpAssist/neos-mcp/compare/1.0.2...1.0.3) (2026-08-13)


### Bug Fixes

* resolve property values on node create, not just update ([4ac618b](https://github.com/UpAssist/neos-mcp/commit/4ac618bf3bddb7b52081e6b7d5ffb9a99b2e3781))

### [1.0.2](https://github.com/UpAssist/neos-mcp/compare/1.0.1...1.0.2) (2026-07-15)


### Bug Fixes

* guard asset property serialization against non-object values ([c0340b2](https://github.com/UpAssist/neos-mcp/commit/c0340b2f62031c820301ec138540383eac603ee1))

## 1.0.1 (2026-06-04)

### Bug fixes

- Remove MCP controllers from `Neos.Neos:Backend` requestPatterns — the WebRedirect entryPoint was intercepting Bearer token API calls and redirecting to `/neos/login`
- Add `X-MCP-Token` header fallback in `checkAuth()` and `ApiTokenProvider` for servers where nginx/PHP-FPM strips the `Authorization` header before PHP sees it

## 0.2.0 (2026-03-25)

### Features

- add getDocumentProperties endpoint and refactor collectDocumentNodes ([9c36f41](https://github.com/UpAssist/neos-mcp/commit/9c36f417c485d246cedca051081afd6f233fdb56))
- initial Neos MCP bridge package ([ff82834](https://github.com/UpAssist/neos-mcp/commit/ff82834ac93f13bf8d665052b009eea4320b40ef))
