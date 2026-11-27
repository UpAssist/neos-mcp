<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * An entity CRUD tool of Editor access. Admin-level, so ToolRegistry only registers these when
 * editorAccess.tools.entityCrud is on and the editor's roles grant the privilege target UpAssist.Neos.Mcp:EntityCrud.
 * EntityCrudService reports bad input as InvalidArgumentException and refused writes as RuntimeException (the REST
 * controller answers 400/404 and 403); here exactly those two classes become tool errors with their message, any
 * other exception (also a subclass of them, e.g. PDOException) the generic error of AbstractTool.
 */
abstract class AbstractEntityCrudTool extends AbstractTool
{
    public const PRIVILEGE_TARGET = 'UpAssist.Neos.Mcp:EntityCrud';

    final protected function run(array $arguments): array
    {
        try {
            return $this->runEntityCrud($arguments);
        } catch (\InvalidArgumentException | \RuntimeException $exception) {
            // Only the exceptions EntityCrudService throws on purpose (exactly these classes) carry a message meant
            // for the caller. Subclasses (PDOException, Doctrine and Flow exceptions, …) go to AbstractTool: logged,
            // generic message.
            if ($exception::class === \InvalidArgumentException::class) {
                throw new BridgeException(400, $exception->getMessage());
            }
            if ($exception::class === \RuntimeException::class) {
                throw new BridgeException(403, $exception->getMessage());
            }
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<mixed>
     */
    abstract protected function runEntityCrud(array $arguments): array;

    /**
     * A JSON object argument (the client passes them as strings), as the REST controller decodes it.
     *
     * @return array<string, mixed>
     */
    protected static function jsonObject(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }
}
