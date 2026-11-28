<?php

namespace NewMeetings\Tests\Fakes;

use NewMeetings\Contracts\Logger;

/**
 * Logger that keeps messages for assertions instead of writing them.
 */
class NullLogger implements Logger
{
    /** @var array<int, array{message: string, context: array<string, mixed>}> */
    public array $errors = [];

    public function error(string $message, array $context = []): void
    {
        $this->errors[] = ['message' => $message, 'context' => $context];
    }
}
