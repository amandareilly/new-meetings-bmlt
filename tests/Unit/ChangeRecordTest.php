<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\ChangeRecord;
use NewMeetings\Core\InvalidResponse;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

class ChangeRecordTest extends TestCase
{
    /**
     * @return array<string, ChangeRecord>
     */
    private function byChangeId(string $file): array
    {
        $out = [];
        foreach (Records::load($file) as $r) {
            $out[(string) $r->changeId()] = $r;
        }

        return $out;
    }

    public function test_casts_strings(): void
    {
        $raw = Fixtures::load('live/changes-window-1155.json');
        $this->assertSame('47626', $raw[array_search('47626', array_column($raw, 'change_id'), true)]['change_id']);

        $records = $this->byChangeId('live/changes-window-1155.json');
        $this->assertCount(23, $records);

        $created = $records['47626'];   // meeting 21430 created published
        $this->assertSame(47626, $created->changeId());
        $this->assertSame(21430, $created->meetingId());
        $this->assertSame(1792879488, $created->dateInt());
        $this->assertSame(1162, $created->serviceBodyId());
        $this->assertSame(ChangeRecord::TYPE_NEW, $created->type());
        $this->assertNull($created->beforePublished());   // a creation record has no "before" snapshot
        $this->assertTrue($created->afterPublished());
        $this->assertTrue($created->isCreation());
        $this->assertFalse($created->isChange());

        $unpublish = $records['47629'];   // meeting 21429 unpublished
        $this->assertTrue($unpublish->beforePublished());
        $this->assertFalse($unpublish->afterPublished());
        $this->assertTrue($unpublish->isChange());
        $this->assertTrue($unpublish->showsPublished());

        $delete = $records['47630'];      // meeting 21429 deleted while unpublished
        $this->assertTrue($delete->isDelete());
        $this->assertFalse($delete->beforePublished());
        $this->assertNull($delete->afterPublished());
        $this->assertFalse($delete->showsPublished());
    }

    public function test_json_data_empty_array(): void
    {
        $info = Fixtures::raw('derived/legacy-missing-published.json')['_derived']['records'];
        $d = array_search('D: json_data is []', $info, true);
        $record = $this->byChangeId('derived/legacy-missing-published.json')[(string) $d];

        $raw = Fixtures::load('derived/legacy-missing-published.json');
        $this->assertSame([], $raw[array_search((string) $d, array_column($raw, 'change_id'), true)]['json_data']);
        $this->assertNull($record->beforePublished());
        $this->assertNull($record->afterPublished());
        $this->assertFalse($record->showsPublished());
    }

    public function test_missing_published_is_null(): void
    {
        $info = Fixtures::raw('derived/legacy-missing-published.json')['_derived']['records'];
        $records = $this->byChangeId('derived/legacy-missing-published.json');
        $flags = [];
        foreach ($info as $changeId => $label) {
            $flags[substr($label, 0, 1)] = [$records[(string) $changeId]->beforePublished(), $records[(string) $changeId]->afterPublished()];
        }

        $this->assertSame([
            'A' => [null, true],
            'B' => [false, null],
            'C' => [null, null],
            'D' => [null, null],
        ], $flags);
    }

    public function test_rollback_is_change(): void
    {
        foreach (Records::load('derived/rollback.json') as $r) {
            $this->assertSame(ChangeRecord::TYPE_ROLLBACK, $r->type());
            $this->assertTrue($r->isChange());
            $this->assertFalse($r->isCreation());
            $this->assertFalse($r->isDelete());
        }
    }

    public function test_published_flag_variants(): void
    {
        $flags = [];
        foreach (['1', 1, true, '0', 0, false, '', 'yes', null] as $value) {
            $row = Records::row(1, 2, 3, 'change', '0', '0');
            $row['json_data']['after']['published'] = $value;
            $flags[] = ChangeRecord::fromArray($row)->afterPublished();
        }

        $this->assertSame([true, true, true, false, false, false, null, null, null], $flags);
    }

    public function test_missing_service_body_is_zero(): void
    {
        $row = Records::row(1, 2, 3, 'new', false, '1');
        unset($row['service_body_id']);

        $this->assertSame(0, ChangeRecord::fromArray($row)->serviceBodyId());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public function malformedProvider(): array
    {
        return [
            'no change_id' => ['change_id', null],
            'change_id zero' => ['change_id', '0'],
            'meeting_id not digits' => ['meeting_id', '21430x'],
            'negative date' => ['date_int', '-5'],
            'float date' => ['date_int', 1.5],
            'no change_type' => ['change_type', null],
            'empty change_type' => ['change_type', ''],
        ];
    }

    /**
     * @dataProvider malformedProvider
     *
     * @param mixed $value
     */
    public function test_malformed_rows_rejected(string $key, $value): void
    {
        $row = Records::row(10, 20, 30, 'change', '0', '1');
        if ($value === null) {
            unset($row[$key]);
        } else {
            $row[$key] = $value;
        }

        $this->expectException(InvalidResponse::class);
        ChangeRecord::fromArray($row);
    }
}
