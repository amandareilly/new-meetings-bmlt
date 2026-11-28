<?php

namespace NewMeetings\Core;

/**
 * One first-publish event from the window's change records (spec §What counts as new):
 * a meeting created published (KIND_CREATED), or changed from unpublished to published
 * (KIND_PUBLISHED_LATER). Each event is judged on its own; a meeting can have several.
 */
class CandidateEvent
{
    public const KIND_CREATED = 'created';
    public const KIND_PUBLISHED_LATER = 'published_later';

    public function __construct(
        private int $meetingId,
        private int $changeId,
        private int $dateInt,
        private string $kind
    ) {
    }

    public static function fromRecord(ChangeRecord $r): self
    {
        return new self(
            $r->meetingId(),
            $r->changeId(),
            $r->dateInt(),
            $r->isCreation() ? self::KIND_CREATED : self::KIND_PUBLISHED_LATER
        );
    }

    public function meetingId(): int
    {
        return $this->meetingId;
    }

    public function changeId(): int
    {
        return $this->changeId;
    }

    /**
     * Unix time of the publish record: the first-publish date if the event passes.
     */
    public function dateInt(): int
    {
        return $this->dateInt;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function isCreated(): bool
    {
        return $this->kind === self::KIND_CREATED;
    }
}
