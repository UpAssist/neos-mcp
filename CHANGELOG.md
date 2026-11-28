# Changelog

All notable changes to this project will be documented in this file. See [standard-version](https://github.com/conventional-changelog/standard-version) for commit guidelines.

## Unreleased – Editor access

Not tagged yet: 2.6.0 ships together with 1.4.0 (Neos 8).

### Changes that can affect existing sites

* The `nodeMutated` signal moved from `McpBridgeController::nodeMutated` to `ContentWriteService::nodeMutated` (same arguments): every write, through the REST API or Editor access, now goes through `ContentWriteService`. A site that connects its own slot to the old signal must connect it to `UpAssist\Neos\Mcp\Service\Content\ContentWriteService`, `nodeMutated` instead.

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
