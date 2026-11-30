<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Service;

use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateCurrentlyDoesNotExist;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateIsDescendant;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeConstraintException;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeNameIsAlreadyCovered;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeTypeNotFound;
use Neos\ContentRepository\Core\SharedModel\Exception\PropertyCannotBeSet;
use Neos\ContentRepository\Core\SharedModel\Exception\ReferenceCannotBeSet;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\WriteFailure;
use UpAssist\Neos\Mcp\Service\DimensionConflictException;

/**
 * A failed write of the REST bridge answers with the status that fits the cause (400 invalid input, 404 a target that
 * does not exist, 409 a structure or constraint violation) and keeps the message; only unexpected failures are a 500.
 */
class WriteFailureTest extends UnitTestCase
{
    /**
     * @return array<string, array{0: \Exception, 1: int}>
     */
    public static function failures(): array
    {
        return [
            'unknown node type' => [new NodeTypeNotFound('Node type "X" is unknown to the node type manager.', 1), 400],
            'unknown property' => [new \InvalidArgumentException('NodeType schema has no property "nope" configured'), 400],
            'property value of the wrong type' => [new PropertyCannotBeSet('Property "priority" cannot be set to a value of type "string"', 1), 400],
            'reference that cannot be set' => [new ReferenceCannotBeSet('Reference "x" cannot be set', 1), 400],
            'invalid date' => [new \RuntimeException('Invalid date format: x', 1712000005), 400],
            'invalid link json' => [new \RuntimeException('Invalid link JSON: {', 1791540101), 400],
            'link without href' => [new \RuntimeException('Link value requires a non-empty "href"', 1791540102), 400],
            'unsupported link value' => [new \RuntimeException('Unsupported link value of type int', 1791540103), 400],
            'too many reference targets' => [new \RuntimeException("Reference 'author' accepts a single node, got 2", 1791540502), 400],
            'reference target of the wrong type' => [new \RuntimeException("Reference 'author' only accepts X", 1791540503), 400],
            'unknown asset' => [new \RuntimeException('Asset not found: x', 1712000004), 404],
            'unknown link target' => [new \RuntimeException('Link target node not found in workspace "mcp": x', 1791540104), 404],
            'unknown reference target' => [new \RuntimeException('Referenced node not found: x', 1791540501), 404],
            'unknown node aggregate' => [new NodeAggregateCurrentlyDoesNotExist('Node aggregate "x" does currently not exist.', 1), 404],
            'node type constraint' => [new NodeConstraintException('Node type "X" is not allowed for child nodes of type Y', 1707561400), 409],
            'node name taken' => [new NodeNameIsAlreadyCovered('Node name "about" is already covered by node aggregate "x".', 1), 409],
            'move below itself' => [new NodeAggregateIsDescendant('Node aggregate "x" is descendant of node aggregate "x"', 1), 409],
            'dimension conflict' => [new DimensionConflictException('Node x only exists in ...'), 409],
            'unexpected runtime exception' => [new \RuntimeException('Something broke', 1234567890), 500],
            'unexpected exception' => [new \Exception('Something broke'), 500],
        ];
    }

    /**
     * @test
     * @dataProvider failures
     */
    public function answersWithTheStatusOfTheCauseAndKeepsTheMessage(\Exception $failure, int $expectedStatus): void
    {
        $bridgeException = WriteFailure::toBridgeException($failure);

        self::assertSame($expectedStatus, $bridgeException->getStatusCode());
        self::assertSame($failure->getMessage(), $bridgeException->getMessage());
    }

    /**
     * @test
     */
    public function aBridgeExceptionPassesUnchanged(): void
    {
        $bridgeException = new BridgeException(422, 'As it was', ['key' => 'value'], 'Unprocessable Entity');

        self::assertSame($bridgeException, WriteFailure::toBridgeException($bridgeException));
    }

    /**
     * @test
     */
    public function statusTextsOfTheClientErrors(): void
    {
        self::assertSame('Bad Request', WriteFailure::toBridgeException(new \InvalidArgumentException('x'))->getStatusText());
        self::assertSame('Not Found', WriteFailure::toBridgeException(new \RuntimeException('x', 1712000004))->getStatusText());
        self::assertSame('Conflict', WriteFailure::toBridgeException(new NodeConstraintException('x', 1))->getStatusText());
        self::assertSame('Internal Server Error', WriteFailure::toBridgeException(new \Exception('x'))->getStatusText());
    }
}
