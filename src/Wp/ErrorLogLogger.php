<?php

namespace NewMeetings\Wp;

use NewMeetings\Contracts\Logger;

/**
 * Logger on PHP's error_log(), one line per message: "[new-meetings-bmlt] message {context as JSON}".
 */
class ErrorLogLogger implements Logger
{
    public const TAG = '[new-meetings-bmlt]';

    public function error(string $message, array $context = []): void
    {
        $line = self::TAG . ' ' . $message;
        if ($context !== []) {
            $line .= ' ' . wp_json_encode($context, JSON_UNESCAPED_SLASHES);
        }
        error_log($line);
    }
}
