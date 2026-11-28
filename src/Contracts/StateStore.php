<?php

namespace NewMeetings\Contracts;

/**
 * Port for the stored state, new_meetings_state (build plan §3.2).
 */
interface StateStore
{
    /**
     * The state as this request sees it (may be a cached copy). [] when there is none.
     *
     * @return array<string, mixed>
     */
    public function read(): array;

    /**
     * Merge-on-write: read the state fresh from storage (never a cached copy), pass it to $fn, and store
     * what $fn returns. Returns the stored state.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     *
     * @return array<string, mixed>
     */
    public function mutate(callable $fn): array;
}
