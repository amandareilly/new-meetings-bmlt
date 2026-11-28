<?php

namespace NewMeetings\Core;

/**
 * One confirmed new meeting: its ID, first-publish time, display row (from GetSearchResults, never from a
 * change snapshot) and whether the date is a truncated-history estimate.
 */
class NewMeeting
{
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
