<?php

namespace NewMeetings\Tests\Fakes;

use NewMeetings\Contracts\StateStore;
use RuntimeException;

/**
 * In-memory StateStore. mutate() passes the current stored value, like a fresh DB read.
 */
class MemoryStateStore implements StateStore
{
    /** @var array<string, mixed> */
    private array $state;

    public int $writes = 0;

    public bool $failWrites = false;

    /** Thrown by read() / mutate() when set (for example an \Error or a TypeError). */
    public ?\Throwable $readError = null;
    public ?\Throwable $writeError = null;

    /**
     * @param array<string, mixed> $state
     */
    public function __construct(array $state = [])
    {
        $this->state = $state;
    }

    public function read(): array
    {
        if ($this->readError !== null) {
            throw $this->readError;
        }

        return $this->state;
    }

    public function mutate(callable $fn): array
    {
        if ($this->writeError !== null) {
            throw $this->writeError;
        }
        if ($this->failWrites) {
            throw new RuntimeException('Simulated write failure');
        }
        $this->state = $fn($this->state);
        $this->writes++;

        return $this->state;
    }
}
