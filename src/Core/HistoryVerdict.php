<?php

namespace NewMeetings\Core;

/**
 * What a meeting's history says about one publish event (Algorithm step 2):
 *
 *  - publishedBefore: a record before the event (by change_id) and inside the dormancy period shows the
 *    meeting published, so the event is a republish;
 *  - truncated: the history may have lost earlier records to the change-log cap (spec §Change-log cap).
 *
 * Cached per change_id, so it converts to and from a plain array.
 */
class HistoryVerdict
{
    public function __construct(
        private bool $publishedBefore,
        private bool $truncated
    ) {
    }

    public function publishedBefore(): bool
    {
        return $this->publishedBefore;
    }

    public function truncated(): bool
    {
        return $this->truncated;
    }

    /**
     * @return array{published_before: bool, truncated: bool}
     */
    public function toArray(): array
    {
        return ['published_before' => $this->publishedBefore, 'truncated' => $this->truncated];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(!empty($data['published_before']), !empty($data['truncated']));
    }
}
