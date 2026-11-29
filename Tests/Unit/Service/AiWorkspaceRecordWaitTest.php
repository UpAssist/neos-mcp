<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Service;

use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Service\AiWorkspaceService;

/**
 * The retry decision of AiWorkspaceService::ensureNameFor() for parallel first calls: wait for the record only when
 * the existing workspace has no record and was created less than RECORD_WAIT_WINDOW_SECONDS ago.
 */
class AiWorkspaceRecordWaitTest extends UnitTestCase
{
    /**
     * @return array<string, array{string|null, string|null, bool}>
     */
    public static function cases(): array
    {
        $noRecord = AiWorkspaceService::noRecordReason();
        return [
            'no record, created just now' => [$noRecord, '2026-11-29 12:00:00.000000', true],
            'no record, created 9.9 s ago' => [$noRecord, '2026-11-29 11:59:50.100000', true],
            'no record, created 10 s ago' => [$noRecord, '2026-11-29 11:59:50.000000', false],
            'no record, created an hour ago' => [$noRecord, '2026-11-29 11:00:00.000000', false],
            'no record, clock of the database 1 s ahead' => [$noRecord, '2026-11-29 12:00:01.000000', true],
            'no record, creation far in the future' => [$noRecord, '2026-11-29 13:00:00.000000', false],
            'no record, no creation event' => [$noRecord, null, false],
            'record of another user, created just now' => ['it was created by Editor access for another user', '2026-11-29 12:00:00.000000', false],
            'other instance, created just now' => ['it is not the workspace instance Editor access created (re-created, pruned or unbound record)', '2026-11-29 12:00:00.000000', false],
            'wrong shape, created just now' => ['its base, classification, owner or roles differ from an AI workspace', '2026-11-29 12:00:00.000000', false],
            'adopted (no refusal)' => [null, '2026-11-29 12:00:00.000000', false],
        ];
    }

    /**
     * @test
     * @dataProvider cases
     */
    public function waitsOnlyForTheRecordOfAJustCreatedWorkspace(?string $refusal, ?string $createdAt, bool $expected): void
    {
        $now = new \DateTimeImmutable('2026-11-29 12:00:00.000000', new \DateTimeZone('UTC'));
        $created = $createdAt === null ? null : new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC'));

        self::assertSame($expected, AiWorkspaceService::shouldWaitForRecord($refusal, $created, $now));
    }

    /**
     * @test
     */
    public function theWaitIsBounded(): void
    {
        self::assertSame(2, AiWorkspaceService::RECORD_RETRIES);
        self::assertSame(200000, AiWorkspaceService::RECORD_RETRY_MICROSECONDS);
        self::assertSame(10, AiWorkspaceService::RECORD_WAIT_WINDOW_SECONDS);
    }
}
