<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Build;

/**
 * The service contract of Editor access: the public methods of the services under UpAssist\Neos\Mcp\Service that
 * Classes/EditorAccess calls, with parameter names, types, defaults and return types, taken from reflection.
 *
 * Classes/EditorAccess is the same code on the Neos 8 line (1.x) and the Neos 9 line (main); only the services below
 * differ. Tests/Fixtures/service-contract.json is the contract, written by Build/export-service-contract.php, and
 * ServiceContractTest compares the services of the current line with it. Both lines carry the same fixture.
 *
 * Add a method to METHODS when EditorAccess starts calling it (grep Classes/EditorAccess for the call), then run
 * the export again.
 */
final class ServiceContract
{
    private const NAMESPACE = 'UpAssist\\Neos\\Mcp\\Service\\';

    /**
     * Class (relative to UpAssist\Neos\Mcp\Service) => the methods EditorAccess calls.
     *
     * @var array<string, list<string>>
     */
    public const METHODS = [
        'AiWorkspaceService' => ['ensureNameFor', 'workspaceNameFor', 'workspaceTitleFor'],
        'BridgeException' => ['__construct'],
        'InvalidDimensionsException' => [],
        'EntityCrudService' => ['createEntity', 'deleteEntity', 'executeAction', 'getEntityConfigurations', 'listEntities', 'showEntity', 'updateEntity'],
        'Content\\ContentReadService' => ['getDocumentProperties', 'getPageContent', 'getSiteContext', 'listNodeTypes', 'listPages', 'listPendingChanges', 'listSites'],
        'Content\\ContentWriteService' => ['createContentNode', 'createDocumentNode', 'createNodeVariant', 'deleteNode', 'moveNode', 'updateNodeProperty'],
        'Content\\AssetService' => ['listAssetTags', 'listAssets', 'uploadAsset'],
        'Content\\PublishService' => ['publish', 'supportsSync', 'syncWorkspace'],
        'Content\\UploadSource' => ['fromBase64'],
        'Content\\NodeLocator' => ['dimensionSelection'],
        'DimensionSelection' => ['parse'],
    ];

    /**
     * Class => constants EditorAccess reads.
     *
     * @var array<string, list<string>>
     */
    public const CONSTANTS = [
        'Content\\UploadSource' => ['MAX_URL_BYTES'],
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function build(): array
    {
        $contract = [];
        foreach (self::METHODS as $relativeName => $methods) {
            $reflection = new \ReflectionClass(self::NAMESPACE . $relativeName);
            $entry = [
                'parent' => $reflection->getParentClass() ? $reflection->getParentClass()->getName() : null,
                'constants' => [],
                'methods' => [],
            ];
            foreach (self::CONSTANTS[$relativeName] ?? [] as $constant) {
                $entry['constants'][$constant] = $reflection->getReflectionConstant($constant)->getValue();
            }
            foreach ($methods as $method) {
                $entry['methods'][$method] = self::describeMethod($reflection->getMethod($method));
            }
            $contract[$relativeName] = $entry;
        }
        return $contract;
    }

    /**
     * @return array<string, mixed>
     */
    private static function describeMethod(\ReflectionMethod $method): array
    {
        $parameters = [];
        foreach ($method->getParameters() as $parameter) {
            $parameters[] = [
                'name' => $parameter->getName(),
                'type' => $parameter->getType()?->__toString(),
                'nullable' => $parameter->getType()?->allowsNull() ?? true,
                'optional' => $parameter->isOptional(),
                'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
                'variadic' => $parameter->isVariadic(),
            ];
        }
        return [
            'public' => $method->isPublic(),
            'static' => $method->isStatic(),
            'parameters' => $parameters,
            'returnType' => $method->getReturnType()?->__toString(),
        ];
    }

    public static function toJson(): string
    {
        return json_encode(self::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
}
