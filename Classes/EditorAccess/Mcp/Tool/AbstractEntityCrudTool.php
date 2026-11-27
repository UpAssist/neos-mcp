<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * An entity CRUD tool of Editor access. Admin-level, so ToolRegistry only registers these when
 * editorAccess.tools.entityCrud is on and the editor's roles grant the privilege target UpAssist.Neos.Mcp:EntityCrud.
 * EntityCrudService reports bad input as InvalidArgumentException and refused writes as RuntimeException (the REST
 * controller answers 400/404 and 403); here both become tool errors with their message.
 */
abstract class AbstractEntityCrudTool extends AbstractTool
{
    public const PRIVILEGE_TARGET = 'UpAssist.Neos.Mcp:EntityCrud';

    final protected function run(array $arguments): array
    {
        try {
            return $this->runEntityCrud($arguments);
        } catch (\InvalidArgumentException $exception) {
            throw new BridgeException(400, $exception->getMessage());
        } catch (\RuntimeException $exception) {
            if ($exception instanceof BridgeException) {
                throw $exception;
            }
            throw new BridgeException(403, $exception->getMessage());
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
