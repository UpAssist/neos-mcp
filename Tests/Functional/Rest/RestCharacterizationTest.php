<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Rest;

use Psr\Http\Message\ResponseInterface;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * Characterization of the REST responses of McpBridgeController and EntityCrudController ("Developer access")
 * on Neos 9. Every case is compared with a JSON snapshot (status code, Content-Type and decoded body); the
 * snapshots are the safety net for moving the controller logic into services.
 *
 * Every case can be followed by read requests that snapshot the resulting state. A missing snapshot is written
 * and the test fails once, so that the new snapshot is reviewed before it is committed. Volatile values
 * (identifiers, dates, preview tokens, random node name suffixes) are replaced by <id>, <date> and <token>
 * before comparing, only for known keys and formats.
 *
 * The fixture (sites, pages, dimensions) comes from ContentRepositoryTestCase.
 */
class RestCharacterizationTest extends ContentRepositoryTestCase
{
    private const TOKEN = 'functional-test-token';

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const SITE = self::SITE_ID;

    private const SITE_MAIN = self::SITE_MAIN_ID;

    private const PAGE = self::ABOUT_ID;

    private const PAGE_MAIN = self::ABOUT_MAIN_ID;

    private const CONTENT = self::INTRO_ID;

    private const CONTACT = self::CONTACT_ID;

    private const BLOG = self::BLOG_ID;

    private const UNKNOWN = 'mcp-test-nope';

    private const DE = ['language' => 'de'];

    private const SEO_PROPERTIES = [
        'titleOverride', 'metaDescription', 'metaKeywords', 'metaRobotsNoindex', 'metaRobotsNofollow',
        'twitterCardType', 'twitterCardCreator', 'twitterCardTitle', 'twitterCardDescription', 'twitterCardImage',
        'canonicalLink', 'openGraphType', 'openGraphTitle', 'openGraphDescription', 'openGraphImage',
        'xmlSitemapChangeFrequency', 'xmlSitemapPriority',
    ];

    /**
     * @return array<string, array<int, mixed>>
     *     case name => [name, HTTP method, action path, arguments, setup, follow-up reads]
     */
    public static function caseProvider(): array
    {
        $page = ['nodeAggregateId' => self::PAGE];
        $cases = [
            // --- McpBridgeController: sites --------------------------------------------------------------------
            'listSites' => ['GET', 'listSites', [], 'mcp'],
            'listSites-unauthorized' => ['GET', 'listSites', [], 'unauthorized'],
            'listSites-wrong-token' => ['GET', 'listSites', [], 'wrong-token'],
            'listSites-x-mcp-token' => ['GET', 'listSites', [], 'x-mcp-token'],
            'listSites-site-argument' => ['GET', 'listSites', ['site' => 'second-site'], 'mcp'],
            'getSiteContext' => ['GET', 'getSiteContext', [], 'mcp'],
            'getSiteContext-site' => ['GET', 'getSiteContext', ['site' => 'second-site'], 'mcp'],
            'getSiteContext-unknown-site' => ['GET', 'getSiteContext', ['site' => 'nope'], 'mcp'],
            'getSiteContext-empty-site' => ['GET', 'getSiteContext', ['site' => ''], 'mcp'],
            'getSiteContext-non-string-site' => ['GET', 'getSiteContext', ['site' => ['second-site']], 'mcp'],
            'getSiteContext-dimensions' => ['GET', 'getSiteContext', ['dimensions' => self::DE], 'mcp'],
            'getSiteContext-dimensions-without-content' => ['GET', 'getSiteContext', ['dimensions' => ['language' => 'fr']], 'mcp'],

            // --- workspace ------------------------------------------------------------------------------------
            'setupWorkspace' => ['POST', 'setupWorkspace', [], 'none', [['GET', 'listPages', []]]],
            'setupWorkspace-existing' => ['POST', 'setupWorkspace', [], 'mcp'],

            // --- reads ----------------------------------------------------------------------------------------
            'listPages' => ['GET', 'listPages', [], 'mcp'],
            'listPages-live' => ['GET', 'listPages', ['workspace' => 'live'], 'none'],
            'listPages-workspace-missing' => ['GET', 'listPages', [], 'none'],
            'listPages-site' => ['GET', 'listPages', ['site' => 'second-site'], 'mcp'],
            'listPages-unknown-site' => ['GET', 'listPages', ['site' => 'nope'], 'mcp'],
            'listPages-unknown-site-unauthorized' => ['GET', 'listPages', ['site' => 'nope'], 'unauthorized'],
            'listPages-dimensions-fallback' => ['GET', 'listPages', ['dimensions' => self::DE], 'mcp'],
            'listPages-dimensions-without-content' => ['GET', 'listPages', ['dimensions' => ['language' => 'fr']], 'mcp'],
            'getPageContent' => ['GET', 'getPageContent', $page, 'mcp'],
            'getPageContent-missing-argument' => ['GET', 'getPageContent', [], 'mcp'],
            'getPageContent-unknown-node' => ['GET', 'getPageContent', ['nodeAggregateId' => self::UNKNOWN], 'mcp'],
            'getPageContent-workspace-missing' => ['GET', 'getPageContent', $page, 'none'],
            'getPageContent-dimensions' => ['GET', 'getPageContent', $page + ['dimensions' => self::DE], 'variant'],
            'getPageContent-dimensions-json-string' => ['GET', 'getPageContent', $page + ['dimensions' => '{"language":"de"}'], 'variant'],
            'getPageContent-dimensions-fallback' => ['GET', 'getPageContent', $page + ['dimensions' => self::DE], 'mcp'],
            'getPageContent-unknown-dimension-value' => ['GET', 'getPageContent', $page + ['dimensions' => ['language' => 'xx']], 'mcp'],
            'getPageContent-unknown-dimension' => ['GET', 'getPageContent', $page + ['dimensions' => ['planet' => 'mars']], 'mcp'],
            'getPageContent-invalid-dimensions-json' => ['GET', 'getPageContent', $page + ['dimensions' => 'not json'], 'mcp'],
            'getPageContent-dimensions-unauthorized' => ['GET', 'getPageContent', $page + ['dimensions' => self::DE], 'unauthorized'],
            'getDocumentProperties' => ['GET', 'getDocumentProperties', $page, 'mcp'],
            'getDocumentProperties-live' => ['GET', 'getDocumentProperties', $page + ['workspace' => 'live'], 'none'],
            'getDocumentProperties-missing-argument' => ['GET', 'getDocumentProperties', [], 'mcp'],
            'getDocumentProperties-unknown-node' => ['GET', 'getDocumentProperties', ['nodeAggregateId' => self::UNKNOWN], 'mcp'],
            'getDocumentProperties-other-site-node' => ['GET', 'getDocumentProperties', ['nodeAggregateId' => self::BLOG], 'mcp'],
            'listNodeTypes' => ['GET', 'listNodeTypes', [], 'mcp'],
            'listNodeTypes-document' => ['GET', 'listNodeTypes', ['filter' => 'document'], 'mcp'],
            'listNodeTypes-all' => ['GET', 'listNodeTypes', ['filter' => 'all'], 'mcp'],

            // --- pending changes ------------------------------------------------------------------------------
            'listPendingChanges' => ['GET', 'listPendingChanges', [], 'mcp'],
            'listPendingChanges-with-changes' => ['GET', 'listPendingChanges', [], 'pending-change'],
            'listPendingChanges-two-sites' => ['GET', 'listPendingChanges', [], 'two-site-changes'],
            'listPendingChanges-site' => ['GET', 'listPendingChanges', ['site' => 'second-site'], 'two-site-changes'],
            'listPendingChanges-site-default' => ['GET', 'listPendingChanges', ['site' => 'test-site'], 'two-site-changes'],
            'listPendingChanges-dimensions' => ['GET', 'listPendingChanges', ['dimensions' => self::DE], 'variant-and-change'],
            'listPendingChanges-unknown-workspace' => ['GET', 'listPendingChanges', ['workspace' => 'nope'], 'mcp'],

            // --- preview --------------------------------------------------------------------------------------
            'getPreviewUrl' => ['GET', 'getPreviewUrl', $page, 'mcp'],
            'getPreviewUrl-missing-argument' => ['GET', 'getPreviewUrl', [], 'mcp'],
            'getPreviewUrl-unknown-node' => ['GET', 'getPreviewUrl', ['nodeAggregateId' => self::UNKNOWN], 'mcp'],
            'getPreviewUrl-site' => ['GET', 'getPreviewUrl', ['nodeAggregateId' => self::BLOG, 'site' => 'second-site'], 'mcp'],
            'getPreviewUrl-dimensions' => ['GET', 'getPreviewUrl', $page + ['dimensions' => self::DE], 'variant'],
            'getPreviewUrl-dimensions-multiple' => ['GET', 'getPreviewUrl', $page + ['dimensions' => ['language' => 'de', 'country' => 'be']], 'mcp'],

            // --- create ---------------------------------------------------------------------------------------
            'createContentNode' => ['POST', 'createContentNode', ['parentNodeAggregateId' => self::PAGE_MAIN, 'nodeType' => self::CONTENT_TYPE, 'properties' => ['title' => 'New content']], 'mcp', [['GET', 'getPageContent', $page]]],
            'createContentNode-creates-workspace' => ['POST', 'createContentNode', ['parentNodeAggregateId' => self::PAGE_MAIN, 'nodeType' => self::CONTENT_TYPE, 'properties' => ['title' => 'New content']], 'none', [['GET', 'listPendingChanges', []]]],
            'createContentNode-missing-argument' => ['POST', 'createContentNode', ['parentNodeAggregateId' => self::PAGE_MAIN], 'mcp'],
            'createContentNode-unknown-parent' => ['POST', 'createContentNode', ['parentNodeAggregateId' => self::UNKNOWN, 'nodeType' => self::CONTENT_TYPE], 'mcp'],
            'createContentNode-unknown-node-type' => ['POST', 'createContentNode', ['parentNodeAggregateId' => self::PAGE_MAIN, 'nodeType' => 'UpAssist.Neos.Mcp:Test.Nope'], 'mcp'],
            'createContentNode-parent-not-in-requested-dimensions' => ['POST', 'createContentNode', ['parentNodeAggregateId' => self::PAGE_MAIN, 'nodeType' => self::CONTENT_TYPE, 'dimensions' => self::DE], 'mcp'],
            'createContentNode-dimensions' => ['POST', 'createContentNode', ['parentNodeAggregateId' => self::PAGE_MAIN, 'nodeType' => self::CONTENT_TYPE, 'properties' => ['title' => 'Neu'], 'dimensions' => self::DE], 'variant', [['GET', 'getPageContent', $page + ['dimensions' => self::DE]], ['GET', 'getPageContent', $page]]],
            'createDocumentNode' => ['POST', 'createDocumentNode', ['parentNodeAggregateId' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'news', 'properties' => ['title' => 'News', 'uriPathSegment' => 'news']], 'mcp', [['GET', 'listPages', []]]],
            'createDocumentNode-generated-name' => ['POST', 'createDocumentNode', ['parentNodeAggregateId' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'properties' => ['title' => 'Anonymous', 'uriPathSegment' => 'anonymous']], 'mcp'],
            'createDocumentNode-insert-after' => ['POST', 'createDocumentNode', ['parentNodeAggregateId' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'team', 'insertAfter' => self::PAGE, 'properties' => ['title' => 'Team', 'uriPathSegment' => 'team']], 'mcp', [['GET', 'listPages', []]]],
            'createDocumentNode-insert-before' => ['POST', 'createDocumentNode', ['parentNodeAggregateId' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'first', 'insertBefore' => self::PAGE, 'properties' => ['title' => 'First', 'uriPathSegment' => 'first']], 'mcp', [['GET', 'listPages', []]]],
            'createDocumentNode-missing-argument' => ['POST', 'createDocumentNode', ['parentNodeAggregateId' => self::SITE], 'mcp'],
            'createDocumentNode-unknown-parent' => ['POST', 'createDocumentNode', ['parentNodeAggregateId' => self::UNKNOWN, 'nodeType' => self::PAGE_TYPE], 'mcp'],
            'createDocumentNode-site' => ['POST', 'createDocumentNode', ['parentNodeAggregateId' => self::SECOND_SITE_ID, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'archive', 'properties' => ['title' => 'Archive', 'uriPathSegment' => 'archive'], 'site' => 'second-site'], 'mcp', [['GET', 'listPages', ['site' => 'second-site']]]],

            // --- move -----------------------------------------------------------------------------------------
            'moveNode-insert-before' => ['POST', 'moveNode', ['nodeAggregateId' => self::CONTACT, 'insertBefore' => self::PAGE], 'mcp', [['GET', 'listPages', []]]],
            'moveNode-insert-after' => ['POST', 'moveNode', ['nodeAggregateId' => self::PAGE, 'insertAfter' => self::CONTACT], 'mcp', [['GET', 'listPages', []]]],
            'moveNode-new-parent' => ['POST', 'moveNode', ['nodeAggregateId' => self::CONTACT, 'newParentId' => self::PAGE], 'mcp', [['GET', 'listPages', []]]],
            'moveNode-missing-argument' => ['POST', 'moveNode', [], 'mcp'],
            'moveNode-no-target' => ['POST', 'moveNode', ['nodeAggregateId' => self::PAGE], 'mcp'],
            'moveNode-two-targets' => ['POST', 'moveNode', ['nodeAggregateId' => self::PAGE, 'insertBefore' => self::CONTACT, 'newParentId' => self::SITE], 'mcp'],
            'moveNode-unknown-node' => ['POST', 'moveNode', ['nodeAggregateId' => self::UNKNOWN, 'insertBefore' => self::PAGE], 'mcp'],
            'moveNode-not-in-requested-dimensions' => ['POST', 'moveNode', ['nodeAggregateId' => self::PAGE, 'insertBefore' => self::CONTACT, 'dimensions' => self::DE], 'mcp'],

            // --- update ---------------------------------------------------------------------------------------
            'updateNodeProperty' => ['POST', 'updateNodeProperty', $page + ['property' => 'title', 'value' => 'About us'], 'mcp', [['GET', 'getDocumentProperties', $page], ['GET', 'getDocumentProperties', $page + ['workspace' => 'live']]]],
            'updateNodeProperty-content' => ['POST', 'updateNodeProperty', ['nodeAggregateId' => self::CONTENT, 'property' => 'title', 'value' => 'Intro changed'], 'mcp', [['GET', 'getPageContent', $page]]],
            'updateNodeProperty-hidden' => ['POST', 'updateNodeProperty', $page + ['property' => '_hidden', 'value' => 'true'], 'mcp', [['GET', 'getDocumentProperties', $page], ['GET', 'listPages', []]]],
            'updateNodeProperty-object-value' => ['POST', 'updateNodeProperty', $page + ['property' => 'title', 'value' => ['a' => 'b']], 'mcp', [['GET', 'getDocumentProperties', $page]]],
            'updateNodeProperty-missing-argument' => ['POST', 'updateNodeProperty', $page, 'mcp'],
            'updateNodeProperty-unknown-node' => ['POST', 'updateNodeProperty', ['nodeAggregateId' => self::UNKNOWN, 'property' => 'title', 'value' => 'x'], 'mcp'],
            'updateNodeProperty-dimensions' => ['POST', 'updateNodeProperty', $page + ['property' => 'title', 'value' => 'Über uns', 'dimensions' => self::DE], 'variant', [['GET', 'getDocumentProperties', $page + ['dimensions' => self::DE]], ['GET', 'getDocumentProperties', $page]]],
            'updateNodeProperty-not-in-requested-dimensions' => ['POST', 'updateNodeProperty', $page + ['property' => 'title', 'value' => 'x', 'dimensions' => self::DE], 'mcp'],

            // --- delete ---------------------------------------------------------------------------------------
            'deleteNode' => ['POST', 'deleteNode', ['nodeAggregateId' => self::CONTENT], 'mcp', [['GET', 'getPageContent', $page], ['GET', 'listPendingChanges', []]]],
            'deleteNode-document' => ['POST', 'deleteNode', ['nodeAggregateId' => self::CONTACT], 'mcp', [['GET', 'listPages', []], ['GET', 'listPages', ['workspace' => 'live']]]],
            'deleteNode-missing-argument' => ['POST', 'deleteNode', [], 'mcp'],
            'deleteNode-unknown-node' => ['POST', 'deleteNode', ['nodeAggregateId' => self::UNKNOWN], 'mcp'],
            'deleteNode-not-in-requested-dimensions' => ['POST', 'deleteNode', $page + ['dimensions' => self::DE], 'mcp'],
            'deleteNode-dimensions' => ['POST', 'deleteNode', $page + ['dimensions' => self::DE], 'variant', [['GET', 'getDocumentProperties', $page + ['dimensions' => self::DE]], ['GET', 'getDocumentProperties', $page]]],

            // --- variants -------------------------------------------------------------------------------------
            'createNodeVariant-missing-argument' => ['POST', 'createNodeVariant', [], 'mcp'],
            'createNodeVariant-missing-dimensions' => ['POST', 'createNodeVariant', $page, 'mcp'],
            'createNodeVariant' => ['POST', 'createNodeVariant', $page + ['dimensions' => self::DE, 'mode' => 'copy'], 'mcp', [['GET', 'getDocumentProperties', $page + ['dimensions' => self::DE]], ['GET', 'getPageContent', $page + ['dimensions' => self::DE]], ['GET', 'listPendingChanges', ['dimensions' => self::DE]]]],
            'createNodeVariant-empty' => ['POST', 'createNodeVariant', $page + ['dimensions' => self::DE, 'mode' => 'empty'], 'mcp', [['GET', 'getDocumentProperties', $page + ['dimensions' => self::DE]], ['GET', 'getPageContent', $page + ['dimensions' => self::DE]]]],
            'createNodeVariant-no-fallback-dimension' => ['POST', 'createNodeVariant', $page + ['dimensions' => ['language' => 'fr']], 'mcp', [['GET', 'getDocumentProperties', $page + ['dimensions' => ['language' => 'fr']]], ['GET', 'listPages', ['dimensions' => ['language' => 'fr']]]]],
            'createNodeVariant-multiple-dimensions' => ['POST', 'createNodeVariant', $page + ['dimensions' => ['language' => 'de', 'country' => 'be']], 'mcp', [['GET', 'getDocumentProperties', $page + ['dimensions' => ['language' => 'de', 'country' => 'be']]]]],
            'createNodeVariant-country-only' => ['POST', 'createNodeVariant', $page + ['dimensions' => ['country' => 'be']], 'mcp', [['GET', 'getDocumentProperties', $page + ['dimensions' => ['country' => 'be']]]]],
            'createNodeVariant-json-string-dimensions' => ['POST', 'createNodeVariant', $page + ['dimensions' => '{"language":"de"}'], 'mcp', [['GET', 'getDocumentProperties', $page + ['dimensions' => self::DE]]]],
            'createNodeVariant-source-dimensions' => ['POST', 'createNodeVariant', $page + ['dimensions' => ['language' => 'fr'], 'sourceDimensions' => '{"language":"de"}'], 'variant', [['GET', 'getDocumentProperties', $page + ['dimensions' => ['language' => 'fr']]]]],
            'createNodeVariant-invalid-source-dimensions' => ['POST', 'createNodeVariant', $page + ['dimensions' => self::DE, 'sourceDimensions' => 'not json'], 'mcp'],
            'createNodeVariant-conflict' => ['POST', 'createNodeVariant', $page + ['dimensions' => self::DE], 'variant'],
            'createNodeVariant-invalid-mode' => ['POST', 'createNodeVariant', $page + ['dimensions' => self::DE, 'mode' => 'nope'], 'mcp'],
            'createNodeVariant-invalid-dimensions' => ['POST', 'createNodeVariant', $page + ['dimensions' => ['language' => 'xx']], 'mcp'],
            'createNodeVariant-unknown-node' => ['POST', 'createNodeVariant', ['nodeAggregateId' => self::UNKNOWN, 'dimensions' => self::DE], 'mcp'],

            // --- publish --------------------------------------------------------------------------------------
            'publishChanges' => ['POST', 'publishChanges', [], 'pending-change', [['GET', 'listPendingChanges', []], ['GET', 'getDocumentProperties', $page + ['workspace' => 'live']]]],
            'publishChanges-site' => ['POST', 'publishChanges', ['site' => 'second-site'], 'two-site-changes', [['GET', 'listPendingChanges', []], ['GET', 'getDocumentProperties', ['nodeAggregateId' => self::BLOG, 'workspace' => 'live', 'site' => 'second-site']], ['GET', 'getDocumentProperties', $page + ['workspace' => 'live']]]],
            'publishChanges-both-sites' => ['POST', 'publishChanges', [], 'two-site-changes', [['GET', 'listPendingChanges', []]]],
            'publishChanges-dimensions' => ['POST', 'publishChanges', ['dimensions' => self::DE], 'variant-and-change', [['GET', 'listPendingChanges', []], ['GET', 'getDocumentProperties', $page + ['workspace' => 'live', 'dimensions' => self::DE]], ['GET', 'getDocumentProperties', $page + ['workspace' => 'live']]]],
            'publishChanges-nothing-to-publish' => ['POST', 'publishChanges', [], 'mcp'],
            'publishChanges-unknown-workspace' => ['POST', 'publishChanges', ['workspace' => 'nope'], 'mcp'],

            // --- assets ---------------------------------------------------------------------------------------
            'listAssets' => ['GET', 'listAssets', ['mediaType' => ''], 'asset'],
            'listAssets-image' => ['GET', 'listAssets', [], 'asset'],
            'listAssets-tag' => ['GET', 'listAssets', ['mediaType' => '', 'tag' => 'rest-tag'], 'asset'],
            'listAssets-unknown-tag' => ['GET', 'listAssets', ['tag' => 'no-such-tag'], 'asset'],
            'listAssets-paging' => ['GET', 'listAssets', ['mediaType' => '', 'limit' => 1, 'offset' => 1], 'asset'],
            'listAssetTags' => ['GET', 'listAssetTags', [], 'asset'],
            'uploadAsset' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64, 'title' => 'Pixel', 'tags' => ['rest-tag'], 'assetCollections' => ['rest-collection']], 'none', [['GET', 'listAssets', ['mediaType' => '']], ['GET', 'listAssetTags', []]]],
            'uploadAsset-duplicate' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64], 'asset', [['GET', 'listAssets', ['mediaType' => '']]]],
            'uploadAsset-allow-duplicate' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64, 'allowDuplicate' => true], 'asset', [['GET', 'listAssets', ['mediaType' => '']]]],
            'uploadAsset-path-in-filename' => ['POST', 'uploadAsset', ['filename' => '../dir\\doc.txt', 'content' => base64_encode('plain text')], 'none'],
            'uploadAsset-missing-argument' => ['POST', 'uploadAsset', ['filename' => 'pixel.png'], 'none'],
            'uploadAsset-invalid-base64' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => '***not base64***'], 'none'],
            'uploadAsset-unauthorized' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64], 'unauthorized', [['GET', 'listAssets', ['mediaType' => '']]]],

            // --- EntityCrudController (no entity of this package is configured in Testing) --------------------
            'entity-listEntities' => ['GET', 'entity/listEntities', [], 'none'],
            'entity-listEntities-unauthorized' => ['GET', 'entity/listEntities', [], 'unauthorized'],
            'entity-listEntities-x-mcp-token' => ['GET', 'entity/listEntities', [], 'x-mcp-token'],
            'entity-list' => ['GET', 'entity/list', ['entity' => 'unknown'], 'none'],
            'entity-list-missing-argument' => ['GET', 'entity/list', [], 'none'],
            'entity-list-unauthorized' => ['GET', 'entity/list', ['entity' => 'unknown'], 'unauthorized'],
            'entity-show' => ['GET', 'entity/show', ['entity' => 'unknown', 'identifier' => 'x'], 'none'],
            'entity-show-missing-argument' => ['GET', 'entity/show', [], 'none'],
            'entity-create' => ['POST', 'entity/create', ['entity' => 'unknown', 'properties' => '{"a":"b"}'], 'none'],
            'entity-create-missing-argument' => ['POST', 'entity/create', [], 'none'],
            'entity-update' => ['POST', 'entity/update', ['entity' => 'unknown', 'identifier' => 'x', 'properties' => '{"a":"b"}'], 'none'],
            'entity-update-missing-argument' => ['POST', 'entity/update', [], 'none'],
            'entity-delete' => ['POST', 'entity/delete', ['entity' => 'unknown', 'identifier' => 'x'], 'none'],
            'entity-delete-missing-argument' => ['POST', 'entity/delete', [], 'none'],
            'entity-execute' => ['POST', 'entity/execute', ['entity' => 'unknown', 'action' => 'a'], 'none'],
            'entity-execute-missing-argument' => ['POST', 'entity/execute', [], 'none'],
        ];

        $dataSet = [];
        foreach ($cases as $name => $case) {
            $dataSet[$name] = [$name, ...$case];
        }
        return $dataSet;
    }

    /**
     * @test
     * @dataProvider caseProvider
     * @param array<string, mixed> $arguments
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $after read requests that follow the case, to snapshot the resulting state
     */
    public function testActionMatchesSnapshot(string $name, string $method, string $action, array $arguments, string $setup, array $after = []): void
    {
        $this->prepare($setup);

        $actual = $this->snapshotOf($this->send($method, $action, $arguments, $setup), $name);
        foreach ($after as [$afterMethod, $afterAction, $afterArguments]) {
            $actual['after'][] = ['request' => $afterMethod . ' ' . $afterAction . ' ' . json_encode($afterArguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
                + $this->snapshotOf($this->send($afterMethod, $afterAction, $afterArguments, 'authorized'), $name);
        }
        $this->assertMatchesSnapshot($name, $actual);
    }

    private function prepare(string $setup): void
    {
        if (in_array($setup, ['mcp', 'pending-change', 'asset', 'variant', 'variant-and-change', 'two-site-changes'], true)) {
            $this->mustSucceed('POST', 'setupWorkspace', []);
        }
        if ($setup === 'pending-change') {
            $this->mustSucceed('POST', 'updateNodeProperty', ['nodeAggregateId' => self::PAGE, 'property' => 'title', 'value' => 'Changed']);
        }
        if ($setup === 'two-site-changes') {
            $this->mustSucceed('POST', 'updateNodeProperty', ['nodeAggregateId' => self::PAGE, 'property' => 'title', 'value' => 'Changed']);
            $this->mustSucceed('POST', 'updateNodeProperty', ['nodeAggregateId' => self::BLOG, 'property' => 'title', 'value' => 'Changed blog', 'site' => 'second-site']);
        }
        if ($setup === 'variant' || $setup === 'variant-and-change') {
            $this->mustSucceed('POST', 'createNodeVariant', ['nodeAggregateId' => self::PAGE, 'dimensions' => self::DE, 'mode' => 'copy']);
        }
        if ($setup === 'variant-and-change') {
            $this->mustSucceed('POST', 'updateNodeProperty', ['nodeAggregateId' => self::PAGE, 'property' => 'title', 'value' => 'Über', 'dimensions' => self::DE]);
        }
        if ($setup === 'asset') {
            $this->mustSucceed('POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64, 'title' => 'Pixel', 'tags' => ['rest-tag'], 'assetCollections' => ['rest-collection']]);
            $this->mustSucceed('POST', 'uploadAsset', ['filename' => 'notes.txt', 'content' => base64_encode('some notes'), 'title' => 'Notes']);
            // listAssets orders by lastModified (seconds): give the fixture assets distinct, older dates so that the
            // order is deterministic and an asset uploaded by the case comes first
            $connection = $this->objectManager->get(\Doctrine\ORM\EntityManagerInterface::class)->getConnection();
            $connection->executeStatement("UPDATE neos_media_domain_model_asset a JOIN neos_flow_resourcemanagement_persistentresource r ON r.persistence_object_identifier = a.resource SET a.lastmodified = IF(r.filename = 'pixel.png', '2020-01-01 10:00:00', '2020-01-02 10:00:00')");
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @param string $auth "unauthorized" (no token), "wrong-token", "x-mcp-token" (token in the X-MCP-Token header) or anything else (Bearer token)
     */
    private function send(string $method, string $action, array $arguments, string $auth): ResponseInterface
    {
        $this->resetContentRuntimeStateBetweenRequests();
        $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_TYPE' => 'application/json'];
        unset($_SERVER['HTTP_X_MCP_TOKEN']);
        if ($auth === 'wrong-token') {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer not-the-token';
        } elseif ($auth === 'x-mcp-token') {
            // McpBridgeController reads the fallback header from $_SERVER, as nginx/PHP-FPM pass it
            $headers['HTTP_X_MCP_TOKEN'] = self::TOKEN;
            $_SERVER['HTTP_X_MCP_TOKEN'] = self::TOKEN;
        } elseif ($auth !== 'unauthorized') {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;
        }
        $url = 'http://localhost/neos/mcp/' . $action;
        try {
            if ($method === 'GET') {
                return $this->browser->request($url . ($arguments !== [] ? '?' . http_build_query($arguments) : ''), 'GET', [], [], $headers);
            }
            return $this->browser->request($url, 'POST', [], [], $headers, json_encode($arguments, JSON_THROW_ON_ERROR));
        } finally {
            unset($_SERVER['HTTP_X_MCP_TOKEN']);
        }
    }

    /**
     * Every real request runs in a fresh process: do not let the site or dimensions memoized by the previous
     * request leak into the next one.
     */
    private function resetContentRuntimeStateBetweenRequests(): void
    {
        $service = $this->objectManager->get(\UpAssist\Neos\Mcp\Service\ContentRepositoryService::class);
        foreach (['defaultSite', 'selectedSite', 'requestedDimensionSpacePoint'] as $property) {
            \Neos\Utility\ObjectAccess::setProperty($service, $property, null, true);
        }
        $this->persistenceManager->clearState();
    }

    /** @param array<string, mixed> $arguments */
    private function mustSucceed(string $method, string $action, array $arguments): void
    {
        $response = $this->send($method, $action, $arguments, 'authorized');
        self::assertSame(200, $response->getStatusCode(), 'setup request ' . $action . ' failed: ' . $response->getBody());
    }

    /**
     * Status, Content-Type and the body. The body is decoded without associative arrays, so that an
     * empty object ({}) and an empty array ([]) stay distinguishable in the snapshot.
     *
     * @return array<string, mixed>
     */
    private function snapshotOf(ResponseInterface $response, string $name): array
    {
        $body = (string)$response->getBody();
        $decoded = json_decode($body, false);
        return [
            'status' => $response->getStatusCode(),
            'contentType' => $response->getHeaderLine('Content-Type'),
            'body' => json_last_error() === JSON_ERROR_NONE ? $this->normalize($decoded, $name) : '(not JSON) ' . $this->normalizeString($this->exceptionSummary($body)),
        ];
    }

    /**
     * A non-JSON body (Flow's exception output) up to where file names, line numbers and the stack trace begin,
     * which differ between Neos 9 versions.
     */
    private function exceptionSummary(string $body): string
    {
        $end = strpos($body, "\nthrown in file");
        return substr($end === false ? $body : substr($body, 0, $end), 0, 300);
    }

    /**
     * Node type lists are limited to the node types of this package's test configuration (the installation
     * provides others). Only known volatile values are replaced, and only when they have the expected format:
     * a value in an unexpected format (or a token where none is expected) stays visible in the snapshot.
     */
    private function normalize(mixed $value, string $name, ?string $key = null): mixed
    {
        if (str_starts_with($name, 'entity-listEntities') && $key === null && (is_array($value) || is_object($value))) {
            // The configured entities come from whichever packages are installed next to this one.
            return '<entity configurations of the installation: ' . (is_array($value) ? 'list' : 'object keyed by entity') . '>';
        }
        if (is_object($value)) {
            $result = new \stdClass();
            foreach (get_object_vars($value) as $k => $v) {
                // Properties that only exist when Neos.Seo is installed.
                if ($key === 'properties' && in_array((string)$k, self::SEO_PROPERTIES, true)) {
                    continue;
                }
                $result->{$k} = $this->normalize($v, $name, (string)$k);
            }
            return $result;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $v) {
                $result[] = $this->normalize($v, $name, $key);
            }
            if ($key === 'nodeTypes') {
                $result = array_values(array_filter($result, static fn ($t) => is_object($t) && str_starts_with((string)($t->name ?? ''), 'UpAssist.Neos.Mcp:Test.')));
            }
            return $result;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (in_array($key, ['expiresAt', 'lastModified'], true) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value) === 1) {
            return '<date>';
        }
        if ($key === 'token' && preg_match('/^[0-9a-f]{64}$/', $value) === 1) {
            return '<token>';
        }
        return $this->normalizeString($value);
    }

    private function normalizeString(string $value): string
    {
        // node and asset identifiers
        $value = (string)preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '<id>', $value);
        // preview token in the preview URL
        $value = (string)preg_replace('/([?&]_mcpPreview=)[0-9a-f]{64}$/', '$1<token>', $value);
        // random suffix of generated node names (createContentNode, createDocumentNode without nodeName)
        $value = (string)preg_replace('/(upassist-neos-mcp-test-(?:contentwithimage|page)-)[0-9a-f]{6}/', '$1<id>', $value);
        // resource SHA1 in the public resource URI
        $value = (string)preg_replace('#(/_Resources/Testing/Persistent/)[0-9a-f]{40}/#', '$1<sha1>/', $value);
        return $value;
    }

    /** @param array<string, mixed> $actual */
    private function assertMatchesSnapshot(string $name, array $actual): void
    {
        $file = __DIR__ . '/Snapshots/' . $name . '.json';
        $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (!file_exists($file)) {
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }
            file_put_contents($file, $json);
            self::fail('Snapshot ' . $name . ' did not exist and was written to ' . $file . '. Review it and run the test again.');
        }
        self::assertSame(file_get_contents($file), $json, 'REST response of case "' . $name . '" differs from its snapshot');
    }
}
