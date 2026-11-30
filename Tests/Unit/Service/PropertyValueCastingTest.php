<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Service;

use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Media\Domain\Model\ImageInterface;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * Values of the REST bridge arrive as strings: numeric strings become numbers for integer and float properties, an
 * empty value clears an asset property. Values that do not fit stay as they are, so that the content repository
 * refuses them with its own message.
 */
class PropertyValueCastingTest extends UnitTestCase
{
    private ContentRepositoryService $service;

    private NodeType $nodeType;

    protected function setUp(): void
    {
        $this->service = new ContentRepositoryService();
        $this->nodeType = new NodeType(
            NodeTypeName::fromString('Vendor.Site:Content.Item'),
            [],
            ['properties' => [
                'priority' => ['type' => 'integer'],
                'ratio' => ['type' => 'float'],
                'visible' => ['type' => 'boolean'],
                'image' => ['type' => ImageInterface::class],
                'title' => ['type' => 'string'],
            ]]
        );
    }

    private function resolve(string $property, mixed $rawValue): mixed
    {
        return $this->service->resolvePropertyValueForNodeType($this->nodeType, $property, $rawValue);
    }

    /**
     * @test
     */
    public function integerStringBecomesAnInteger(): void
    {
        self::assertSame(5, $this->resolve('priority', '5'));
        self::assertSame(-12, $this->resolve('priority', ' -12 '));
        self::assertSame(7, $this->resolve('priority', 7));
    }

    /**
     * @test
     */
    public function nonNumericStringForAnIntegerStaysAString(): void
    {
        self::assertSame('abc', $this->resolve('priority', 'abc'));
        self::assertSame('1.5', $this->resolve('priority', '1.5'));
    }

    /**
     * @test
     */
    public function numericStringBecomesAFloat(): void
    {
        self::assertSame(1.5, $this->resolve('ratio', '1.5'));
        self::assertSame(2.0, $this->resolve('ratio', '2'));
        self::assertSame(2.0, $this->resolve('ratio', 2));
        self::assertSame('abc', $this->resolve('ratio', 'abc'));
    }

    /**
     * @test
     */
    public function booleanStrings(): void
    {
        self::assertTrue($this->resolve('visible', 'true'));
        self::assertTrue($this->resolve('visible', '1'));
        self::assertFalse($this->resolve('visible', 'false'));
        self::assertFalse($this->resolve('visible', '0'));
    }

    /**
     * @test
     */
    public function emptyValueClearsAnAssetProperty(): void
    {
        self::assertNull($this->resolve('image', ''));
        self::assertNull($this->resolve('image', '  '));
        self::assertNull($this->resolve('image', 'null'));
        self::assertNull($this->resolve('image', null));
    }

    /**
     * @test
     */
    public function stringPropertyKeepsNumericStrings(): void
    {
        self::assertSame('5', $this->resolve('title', '5'));
    }
}
