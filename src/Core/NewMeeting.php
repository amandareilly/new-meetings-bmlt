<?php

namespace NewMeetings\Core;

/**
 * One confirmed new meeting: its ID, first-publish time, display row (from GetSearchResults, never from a
 * change snapshot) and whether the date is a truncated-history estimate.
 *
 * After Repeats::combine() it can stand for the same meeting on several days: see members().
 */
class NewMeeting
{
    /** @var self[] */
    private array $members = [];

    /**
     * @param array<string, mixed> $row
     */
    public function __construct(
        private int $id,
        private int $firstPublishTs,
        private array $row,
        private bool $viaTruncation = false
    ) {
    }

    public function id(): int
    {
        return $this->id;
    }

    public function firstPublishTs(): int
    {
        return $this->firstPublishTs;
    }

    /**
     * The GetSearchResults row, as sent.
     *
     * @return array<string, mixed>
     */
    public function row(): array
    {
        return $this->row;
    }

    /**
     * This meeting for a whole group (Repeats::combine()). Members are never stored: toArray() leaves them out.
     *
     * @param self[] $members
     */
    public function withMembers(array $members): self
    {
        $copy = clone $this;
        $copy->members = $members;

        return $copy;
    }

    /**
     * The meetings this one stands for: itself, or the whole group.
     *
     * @return self[]
     */
    public function members(): array
    {
        return $this->members === [] ? [$this] : $this->members;
    }

    public function viaTruncation(): bool
    {
        return $this->viaTruncation;
    }

    /**
     * @return array{id: int, first_publish: int, via_truncation: bool, row: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'first_publish' => $this->firstPublishTs,
            'via_truncation' => $this->viaTruncation,
            'row' => $this->row,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['id'] ?? 0),
            (int) ($data['first_publish'] ?? 0),
            is_array($data['row'] ?? null) ? $data['row'] : [],
            !empty($data['via_truncation'])
        );
    }
}
