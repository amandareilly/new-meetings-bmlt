<?php

namespace NewMeetings\Core;

/**
 * One GetChanges record, with its string values cast once, here (Delta S2).
 *
 * Only what the algorithm reads is kept: the IDs, the time, the change type, the body the change is filed
 * under, and the "published" flag of each snapshot. A snapshot without a "published" key, or no snapshot at
 * all (json_data is [] on some records), gives null: neither published nor unpublished (Delta S5).
 *
 * comdef_change_type_rollback exists only in legacy records; isChange() treats it like a change (spec
 * §Edge cases).
 */
class ChangeRecord
{
    public const TYPE_NEW = 'comdef_change_type_new';
    public const TYPE_CHANGE = 'comdef_change_type_change';
    public const TYPE_DELETE = 'comdef_change_type_delete';
    public const TYPE_ROLLBACK = 'comdef_change_type_rollback';

    public function __construct(
        private int $changeId,
        private int $meetingId,
        private int $dateInt,
        private string $type,
        private int $serviceBodyId,
        private ?bool $beforePublished,
        private ?bool $afterPublished
    ) {
    }

    /**
     * Build from one row of a GetChanges response.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidResponse When an ID, the date or the change type is missing or malformed.
     */
    public static function fromArray(array $row): self
    {
        $type = $row['change_type'] ?? null;
        if (!is_string($type) || $type === '') {
            throw self::invalid('has no change_type');
        }

        $json = $row['json_data'] ?? null;
        $json = is_array($json) ? $json : [];

        return new self(
            self::int($row, 'change_id', true),
            self::int($row, 'meeting_id', true),
            self::int($row, 'date_int', false),
            $type,
            array_key_exists('service_body_id', $row) ? self::int($row, 'service_body_id', false) : 0,
            self::published($json['before'] ?? null),
            self::published($json['after'] ?? null)
        );
    }

    public function changeId(): int
    {
        return $this->changeId;
    }

    public function meetingId(): int
    {
        return $this->meetingId;
    }

    /**
     * Unix time of the change (UTC, assuming the server's database session is UTC: spec §Edge cases).
     */
    public function dateInt(): int
    {
        return $this->dateInt;
    }

    /**
     * The change_type as sent, for example "comdef_change_type_new".
     */
    public function type(): string
    {
        return $this->type;
    }

    /**
     * The body this change is filed under: the meeting's body after the change. 0 when the row had none.
     */
    public function serviceBodyId(): int
    {
        return $this->serviceBodyId;
    }

    /**
     * json_data.before.published: true for "1", false for "0", null when there is no such flag.
     */
    public function beforePublished(): ?bool
    {
        return $this->beforePublished;
    }

    /**
     * json_data.after.published: true for "1", false for "0", null when there is no such flag.
     */
    public function afterPublished(): ?bool
    {
        return $this->afterPublished;
    }

    public function isCreation(): bool
    {
        return $this->type === self::TYPE_NEW;
    }

    /**
     * A change, or a legacy rollback (treated like a change).
     */
    public function isChange(): bool
    {
        return $this->type === self::TYPE_CHANGE || $this->type === self::TYPE_ROLLBACK;
    }

    public function isDelete(): bool
    {
        return $this->type === self::TYPE_DELETE;
    }

    /**
     * Either snapshot says the meeting was published.
     */
    public function showsPublished(): bool
    {
        return $this->beforePublished === true || $this->afterPublished === true;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function int(array $row, string $key, bool $positive): int
    {
        $value = $row[$key] ?? null;
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < ($positive ? 1 : 0)) {
            throw self::invalid('has a missing or non-integer ' . $key);
        }

        return $value;
    }

    /**
     * @param mixed $snapshot
     */
    private static function published($snapshot): ?bool
    {
        if (!is_array($snapshot) || !array_key_exists('published', $snapshot)) {
            return null;
        }
        $flag = $snapshot['published'];
        if (in_array($flag, ['1', 1, true], true)) {
            return true;
        }
        if (in_array($flag, ['0', 0, false], true)) {
            return false;
        }

        return null;
    }

    private static function invalid(string $problem): InvalidResponse
    {
        return new InvalidResponse('GetChanges: a record ' . $problem);
    }
}
