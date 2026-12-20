<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\audit;

use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditDetailEnum;
use actra\backend\libs\audit\AuditEntry;
use PHPUnit\Framework\TestCase;

/**
 * Project-supplied detail values (e.g. the title of deleted content) always fit into the `details` column.
 */
final class AuditEntryTest extends TestCase
{
    public function testALongValueIsCutWithAnEllipsis(): void
    {
        $json = $this->entry(title: str_repeat(string: 'ä', times: AuditEntry::MAX_DETAIL_LENGTH + 500))->detailsToJson();

        $title = $this->title(json: $json);
        $this->assertSame(AuditEntry::MAX_DETAIL_LENGTH, mb_strlen(string: $title));
        $this->assertStringEndsWith('ä…', $title);
    }

    public function testAValueOfMaximumLengthStaysAsItIs(): void
    {
        $value = str_repeat(string: 'a', times: AuditEntry::MAX_DETAIL_LENGTH);

        $this->assertSame($value, $this->title(json: $this->entry(title: $value)->detailsToJson()));
    }

    public function testInvalidUtf8IsReplacedInsteadOfThrowing(): void
    {
        $this->assertSame("Bild-\u{FFFD}.jpg", $this->title(json: $this->entry(title: "Bild-\xE9.jpg")->detailsToJson()));
    }

    private function entry(string $title): AuditEntry
    {
        return new AuditEntry(
            action: AuditActionEnum::CONTENT_DELETED,
            actorUserId: null,
            actorName: '',
            impersonatorUserId: null,
            impersonatorName: '',
            targetUserId: null,
            targetName: '',
            ipAddress: '192.0.2.7',
            details: [AuditDetailEnum::CONTENT_TITLE->value => $title],
        );
    }

    private function title(string $json): string
    {
        $details = json_decode(json: $json, associative: true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($details);
        $this->assertArrayHasKey(AuditDetailEnum::CONTENT_TITLE->value, $details);
        $title = $details[AuditDetailEnum::CONTENT_TITLE->value];
        $this->assertIsString($title);

        return $title;
    }
}
