<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateCurrentlyDoesNotExist;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateIsDescendant;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeConstraintException;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeNameIsAlreadyCovered;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeTypeNotFound;
use Neos\ContentRepository\Core\SharedModel\Exception\PropertyCannotBeSet;
use Neos\ContentRepository\Core\SharedModel\Exception\ReferenceCannotBeSet;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\DimensionConflictException;

/**
 * REST bridge: the BridgeException a failed write answers with, by the cause of the failure (its class, or the code of
 * the exceptions ContentRepositoryService throws). The message is kept.
 *
 * - 400 invalid input: an unknown node type or property, a value the property does not take (type, date, link) or a
 *   reference value that is not accepted;
 * - 404 a target that does not exist: asset, link target node, reference target, sibling or parent node;
 * - 409 a structure or constraint violation: node type constraints, a node name that is taken, a move below itself,
 *   and dimension conflicts (their own status);
 * - 500 anything else.
 */
final class WriteFailure
{
    /** Codes of the RuntimeExceptions of ContentRepositoryService for a target that does not exist. */
    private const NOT_FOUND_CODES = [
        1712000004, // Asset not found
        1791540104, // Link target node not found
        1791540501, // Referenced node not found
    ];

    /** Codes of the RuntimeExceptions of ContentRepositoryService for an invalid value. */
    private const BAD_REQUEST_CODES = [
        1712000005, // Invalid date format
        1791540101, // Invalid link JSON
        1791540102, // Link value requires a non-empty "href"
        1791540103, // Unsupported link value
        1791540502, // a single reference with more than one target
        1791540503, // a reference target of a node type the reference does not accept
    ];

    public static function toBridgeException(\Exception $exception): BridgeException
    {
        if ($exception instanceof BridgeException) {
            return $exception;
        }
        if ($exception instanceof DimensionConflictException) {
            return new BridgeException($exception->getStatusCode(), $exception->getMessage());
        }
        $status = match (true) {
            $exception instanceof NodeTypeNotFound,
            $exception instanceof PropertyCannotBeSet,
            $exception instanceof ReferenceCannotBeSet,
            $exception instanceof \InvalidArgumentException => 400,
            $exception instanceof NodeAggregateCurrentlyDoesNotExist => 404,
            $exception instanceof NodeConstraintException,
            $exception instanceof NodeNameIsAlreadyCovered,
            $exception instanceof NodeAggregateIsDescendant => 409,
            $exception instanceof \RuntimeException && in_array($exception->getCode(), self::NOT_FOUND_CODES, true) => 404,
            $exception instanceof \RuntimeException && in_array($exception->getCode(), self::BAD_REQUEST_CODES, true) => 400,
            default => 500,
        };
        return new BridgeException($status, $exception->getMessage(), [], match ($status) {
            400 => 'Bad Request',
            404 => 'Not Found',
            409 => 'Conflict',
            default => 'Internal Server Error',
        });
    }
}
