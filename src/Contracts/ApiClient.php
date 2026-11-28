<?php

namespace NewMeetings\Contracts;

use NewMeetings\Core\ApiException;

/**
 * Port for one call to a root server's Semantic API
 * ({root}/client_interface/json/?switcher={switcher}&...).
 */
interface ApiClient
{
    /**
     * Perform one GET and return the decoded JSON body.
     *
     * Parameter keys that end in "[]" (for example "meeting_ids[]") take a list of values and are sent
     * once per value. Every other value is a scalar. Implementations write "[]" as "%5B%5D".
     *
     * @param string               $root     Normalised root server URL (no trailing slash, no "*.php").
     * @param string               $switcher API switcher, for example "GetChanges".
     * @param array<string, mixed> $params   Query parameters, in the order they should be sent.
     *
     * @return array<mixed> The decoded JSON value (always an array, possibly empty).
     *
     * @throws ApiException On a transport error, a non-2xx status, an empty body or invalid JSON.
     */
    public function get(string $root, string $switcher, array $params): array;
}
