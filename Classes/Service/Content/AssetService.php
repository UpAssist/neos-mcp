<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Persistence\QueryInterface;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Model\AssetCollection;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Model\Tag;
use Neos\Media\Domain\Repository\AssetCollectionRepository;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Media\Domain\Repository\TagRepository;
use Neos\Media\Domain\Strategy\AssetModelMappingStrategyInterface;
use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * Listing and uploading assets of the Neos Media Manager. Used by the REST bridge
 * ("Developer access") and by the MCP tools ("Editor access"). Independent of the content repository: the
 * same as on Neos 8 (1.x), apart from the line format.
 *
 * @Flow\Scope("singleton")
 */
class AssetService
{
    /**
     * @Flow\Inject
     * @var AssetRepository
     */
    protected $assetRepository;

    /**
     * @Flow\Inject
     * @var TagRepository
     */
    protected $tagRepository;

    /**
     * @Flow\Inject
     * @var AssetCollectionRepository
     */
    protected $assetCollectionRepository;

    /**
     * @Flow\Inject
     * @var ResourceManager
     */
    protected $resourceManager;

    /**
     * @Flow\Inject
     * @var AssetModelMappingStrategyInterface
     */
    protected $assetModelMappingStrategy;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * Assets filtered by media type prefix (e.g. "image") and tag label, newest first.
     *
     * @return array<string, mixed>
     */
    public function listAssets(string $mediaType = 'image', string $tag = '', int $limit = 50, int $offset = 0): array
    {
        $query = $this->assetRepository->createQuery();
        $constraints = [];

        if ($mediaType !== '') {
            $constraints[] = $query->like('resource.mediaType', $mediaType . '/%');
        }

        if ($tag !== '') {
            // Filter in the query (not afterwards), so total, limit and offset describe the filtered set.
            $tagObject = $this->tagRepository->findOneByLabel($tag);
            if ($tagObject === null) {
                return [
                    'assets' => [],
                    'total' => 0,
                    'limit' => $limit,
                    'offset' => $offset,
                    'mediaTypeFilter' => $mediaType,
                    'tagFilter' => $tag,
                ];
            }
            $constraints[] = $query->contains('tags', $tagObject);
        }

        if (!empty($constraints)) {
            $query->matching($query->logicalAnd($constraints));
        }

        // Count before limit/offset are applied: count() honours them, which would cap total at the page size.
        $total = $query->count();

        $query->setOrderings(['lastModified' => QueryInterface::ORDER_DESCENDING]);
        $query->setLimit($limit);
        $query->setOffset($offset);

        $result = [];
        foreach ($query->execute() as $asset) {
            $resource = $asset->getResource();
            $tags = [];
            foreach ($asset->getTags() as $assetTag) {
                $tags[] = $assetTag->getLabel();
            }

            $collections = [];
            foreach ($asset->getAssetCollections() as $collection) {
                $collections[] = $collection->getTitle();
            }

            $result[] = [
                'identifier' => $this->persistenceManager->getIdentifierByObject($asset),
                'title' => $asset->getTitle() ?: '',
                'caption' => $asset->getCaption() ?: '',
                'filename' => $resource ? $resource->getFilename() : '',
                'mediaType' => $resource ? $resource->getMediaType() : '',
                'fileSize' => $resource ? $resource->getFileSize() : 0,
                'tags' => $tags,
                'collections' => $collections,
                'lastModified' => $asset->getLastModified() ? $asset->getLastModified()->format('c') : null,
            ];
        }

        return [
            'assets' => $result,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'mediaTypeFilter' => $mediaType,
            'tagFilter' => $tag,
        ];
    }

    /**
     * @return array{tags: array<int, array{identifier: string, label: string}>}
     */
    public function listAssetTags(): array
    {
        $result = [];
        foreach ($this->tagRepository->findAll() as $tag) {
            $result[] = [
                'identifier' => $this->persistenceManager->getIdentifierByObject($tag),
                'label' => $tag->getLabel(),
            ];
        }
        return ['tags' => $result];
    }

    /**
     * Imports a file into the Media Manager. If an asset with identical file content already
     * exists, that asset is returned instead of creating a duplicate (unless allowDuplicate is set).
     *
     * Metadata keys (all optional): title, caption, copyrightNotice (strings), tags (tag labels,
     * missing tags are created), assetCollections (collection titles, missing ones are created),
     * allowDuplicate (bool).
     *
     * @param array<string, mixed> $metadata
     * @return array{success: bool, duplicate: bool, asset: array<string, mixed>}
     * @throws BridgeException 400 for an invalid source, 500 when the import fails
     */
    public function uploadAsset(UploadSource $source, array $metadata = []): array
    {
        $title = (string)($metadata['title'] ?? '');
        $caption = (string)($metadata['caption'] ?? '');
        $copyrightNotice = (string)($metadata['copyrightNotice'] ?? '');
        $tags = (array)($metadata['tags'] ?? []);
        $assetCollections = (array)($metadata['assetCollections'] ?? []);
        $allowDuplicate = (bool)($metadata['allowDuplicate'] ?? false);

        ['binary' => $binary, 'filename' => $filename] = $source->read();

        try {
            if (!$allowDuplicate) {
                $existing = $this->assetRepository->findOneByResourceSha1(sha1($binary));
                if ($existing !== null) {
                    return [
                        'success' => true,
                        'duplicate' => true,
                        'asset' => $this->serializeAsset($existing),
                    ];
                }
            }

            $resource = $this->resourceManager->importResourceFromContent($binary, $filename);
            $assetClassName = $this->assetModelMappingStrategy->map($resource);
            /** @var Asset $asset */
            $asset = new $assetClassName($resource);

            if ($title !== '') {
                $asset->setTitle($title);
            }
            if ($caption !== '') {
                $asset->setCaption($caption);
            }
            if ($copyrightNotice !== '') {
                $asset->setCopyrightNotice($copyrightNotice);
            }

            foreach (array_unique(array_filter(array_map('trim', $tags))) as $label) {
                $tag = $this->tagRepository->findOneByLabel($label);
                if ($tag === null) {
                    $tag = new Tag($label);
                    $this->tagRepository->add($tag);
                }
                $asset->addTag($tag);
            }

            $this->assetRepository->add($asset);

            foreach (array_unique(array_filter(array_map('trim', $assetCollections))) as $collectionTitle) {
                $collection = $this->assetCollectionRepository->findOneByTitle($collectionTitle);
                if ($collection === null) {
                    $collection = new AssetCollection($collectionTitle);
                    $this->assetCollectionRepository->add($collection);
                }
                if ($collection->addAsset($asset)) {
                    $asset->getAssetCollections()->add($collection);
                }
                $this->assetCollectionRepository->update($collection);
            }

            $this->persistenceManager->persistAll();

            return [
                'success' => true,
                'duplicate' => false,
                'asset' => $this->serializeAsset($asset),
            ];
        } catch (\Exception $e) {
            throw new BridgeException(500, $e->getMessage(), [], 'Internal Server Error');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeAsset(AssetInterface $asset): array
    {
        $resource = $asset->getResource();
        $tags = [];
        foreach ($asset->getTags() as $assetTag) {
            $tags[] = $assetTag->getLabel();
        }
        $collections = [];
        foreach ($asset->getAssetCollections() as $collection) {
            $collections[] = $collection->getTitle();
        }

        return [
            'identifier' => $this->persistenceManager->getIdentifierByObject($asset),
            'title' => $asset->getTitle() ?: '',
            'caption' => $asset->getCaption() ?: '',
            'filename' => $resource ? $resource->getFilename() : '',
            'mediaType' => $resource ? $resource->getMediaType() : '',
            'fileSize' => $resource ? (int) $resource->getFileSize() : 0,
            'assetType' => (new \ReflectionClass($asset))->getShortName(),
            'publicUri' => $resource ? $this->resourceManager->getPublicPersistentResourceUri($resource) : null,
            'tags' => $tags,
            'collections' => $collections,
        ];
    }
}
