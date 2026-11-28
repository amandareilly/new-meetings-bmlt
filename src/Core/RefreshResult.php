<?php

namespace NewMeetings\Core;

/**
 * The outcome of one successful refresh: the confirmed list (newest first), the state delta to merge,
 * whether the server is an aggregator (then the list is empty and no last good list is written), and
 * diagnostics for the status panel.
 */
class RefreshResult
{
    /**
     * @param NewMeeting[]         $meetings
     * @param array<string, mixed> $diagnostics
     */
    public function __construct(
        private array $meetings,
        private StateDelta $delta,
        private bool $aggregator,
        private array $diagnostics
    ) {
    }

    /**
     * @return NewMeeting[]
     */
    public function meetings(): array
    {
        return $this->meetings;
    }

    public function delta(): StateDelta
    {
        return $this->delta;
    }

    public function aggregator(): bool
    {
        return $this->aggregator;
    }

    /**
     * @return array<string, mixed>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }
}
