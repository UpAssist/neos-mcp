<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\AssetService;
use UpAssist\Neos\Mcp\Service\Content\UploadSource;

/**
 * MCP tool `neos_upload_asset` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class UploadAssetTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var AssetService
     */
    protected $assetService;

    public static function name(): string
    {
        return 'neos_upload_asset';
    }

    public static function description(): string
    {
        return 'Upload a file (image, PDF, video, …) into the Neos Media Manager. Provide exactly one source: a local file_path, a url to download, or base64_content. If a file with identical content already exists, the existing asset is returned (duplicate: true). The returned identifier can be used as value for image/asset properties via neos_update_node_property.'
            . ' ' . 'Editor access: there is no file_path (the server cannot read your files); pass a url (https only, public hosts only, no redirects, at most 20 MiB) or base64_content (at most about 3 MiB of file data: the request body is limited to about 4 MiB). The asset goes into the shared Media Manager at once, not into your AI workspace: other editors see it, and its resource URL is public, even before anything is published. Missing tags and asset collections are created for the whole site.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'url' => [
                    'type' => 'string',
                    'description' => 'HTTP(S) URL of a file to download and upload',
                ],
                'base64_content' => [
                    'type' => 'string',
                    'description' => 'Base64 encoded file content (data URI prefix allowed); requires filename',
                ],
                'filename' => [
                    'type' => 'string',
                    'description' => 'Target filename incl. extension. Defaults to the name from file_path or url.',
                ],
                'title' => [
                    'type' => 'string',
                    'default' => '',
                    'description' => 'Asset title',
                ],
                'caption' => [
                    'type' => 'string',
                    'default' => '',
                    'description' => 'Asset caption',
                ],
                'copyright_notice' => [
                    'type' => 'string',
                    'default' => '',
                    'description' => 'Copyright notice',
                ],
                'tags' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                    ],
                    'default' => [],
                    'description' => 'Tag labels to assign; missing tags are created',
                ],
                'asset_collections' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                    ],
                    'default' => [],
                    'description' => 'Asset collection titles to add the asset to; missing collections are created',
                ],
                'allow_duplicate' => [
                    'type' => 'boolean',
                    'default' => false,
                    'description' => 'Create a new asset even if identical content already exists',
                ],
            ],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    public static function requiredScope(): string
    {
        return self::SCOPE_WRITE;
    }

    protected function run(array $arguments): array
    {
        $this->aiWorkspaceName();
        if (array_key_exists('file_path', $arguments)) {
            // not in the schema (the SDK refuses it already); never read a file of the server
            throw new BridgeException(400, 'file_path is not available in Editor access; pass url or base64_content.');
        }
        $url = self::optionalString($arguments, 'url');
        $base64 = self::optionalString($arguments, 'base64_content');
        if (($url === null) === ($base64 === null)) {
            throw new BridgeException(400, 'Provide exactly one of url or base64_content.');
        }
        $filename = self::string($arguments, 'filename');
        if ($url !== null) {
            $download = $this->remoteUrlGuard()->fetch($url);
            $filename = $filename !== '' ? $filename : $download['filename'];
            if ($filename === '') {
                throw new BridgeException(400, 'Could not derive a filename from the URL, please pass filename.');
            }
            $source = UploadSource::fromBase64(base64_encode($download['binary']), $filename);
        } else {
            if ($filename === '') {
                throw new BridgeException(400, 'filename is required when using base64_content.');
            }
            $source = UploadSource::fromBase64((string)preg_replace('/^data:[^;]+;base64,/', '', $base64), $filename);
        }
        return $this->assetService->uploadAsset($source, [
            'title' => self::string($arguments, 'title'),
            'caption' => self::string($arguments, 'caption'),
            'copyrightNotice' => self::string($arguments, 'copyright_notice'),
            'tags' => self::stringList($arguments['tags'] ?? []),
            'assetCollections' => self::stringList($arguments['asset_collections'] ?? []),
            'allowDuplicate' => ($arguments['allow_duplicate'] ?? false) === true,
        ]);
    }

    protected function remoteUrlGuard(): RemoteUrlGuard
    {
        return new RemoteUrlGuard(null, $this->logger);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
