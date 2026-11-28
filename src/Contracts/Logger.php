<?php

namespace NewMeetings\Contracts;

/**
 * Port for error logging.
 */
interface Logger
{
    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void;
}
