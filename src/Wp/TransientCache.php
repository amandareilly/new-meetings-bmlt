<?php

namespace NewMeetings\Wp;

use NewMeetings\Contracts\Cache;

/**
 * Cache on WordPress transients. Every key gets the new_meetings_ prefix, so uninstall can find the rows
 * (build plan §3.3). With an external object cache the transients live there and simply expire.
 */
class TransientCache implements Cache
{
    public const PREFIX = 'new_meetings_';

    public function get(string $key): mixed
    {
        $value = get_transient(self::PREFIX . $key);

        return $value === false ? null : $value;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        set_transient(self::PREFIX . $key, $value, max(1, $ttl));
    }

    public function delete(string $key): void
    {
        delete_transient(self::PREFIX . $key);
    }
}
