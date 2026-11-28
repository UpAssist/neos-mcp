<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit;

use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Build\ServiceContract;

require_once __DIR__ . '/../../Build/ServiceContract.php';

/**
 * Classes/EditorAccess is shared byte for byte between the Neos 8 line and the Neos 9 line and calls the services
 * below. Tests/Fixtures/service-contract.json (written by Build/export-service-contract.php) pins what those services
 * look like: class, method names, parameter names, types, defaults, nullability, return types, static-ness. When this
 * test fails, either the services drifted from the other line or the contract changed on purpose: then export it
 * again and make the same change on the other line.
 */
class ServiceContractTest extends UnitTestCase
{
    private const FIXTURE = __DIR__ . '/../Fixtures/service-contract.json';

    public function testServicesMatchContract(): void
    {
        self::assertFileExists(self::FIXTURE, 'Run Build/export-service-contract.php');
        $expected = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(array_keys(ServiceContract::METHODS), array_keys($expected), 'the classes of the contract');
        $actual = ServiceContract::build();
        foreach ($expected as $class => $contract) {
            self::assertSame($contract, json_decode(json_encode($actual[$class], JSON_THROW_ON_ERROR), true), $class);
        }
    }

    public function testContractIsNotEmpty(): void
    {
        $expected = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('ensureNameFor', $expected['AiWorkspaceService']['methods']);
        self::assertSame('string', $expected['AiWorkspaceService']['methods']['ensureNameFor']['returnType']);
        self::assertTrue($expected['Content\\UploadSource']['methods']['fromBase64']['static']);
        self::assertFalse($expected['Content\\PublishService']['methods']['supportsSync']['static']);
    }
}
