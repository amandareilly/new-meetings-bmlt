<?php

namespace NewMeetings\Wp;

use NewMeetings\Contracts\ApiClient;
use NewMeetings\Core\ApiException;
use NewMeetings\Core\Url;

/**
 * ApiClient on wp_safe_remote_get(), which refuses private and loopback addresses and any port other
 * than 80, 443 and 8080.
 *
 * A non-2xx status, a WP_Error, an empty body or invalid JSON throws ApiException. The exception carries
 * the root and switcher only, never the query string.
 */
class WpApiClient implements ApiClient
{
    public const TIMEOUT = 5;
    public const USER_AGENT = 'Mozilla/5.0 (compatible) +NewMeetingsBMLT';
    /** 4 MB: a zone-level 30-day log is about 820 KB, and the whole-server bootstrap about 0.8 MB. */
    public const SIZE_LIMIT = 4194304;

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    public function get(string $root, string $switcher, array $params): array
    {
        $url = Url::api($root, $switcher, $params);
        $shortUrl = Url::api($root, $switcher);

        $response = wp_safe_remote_get(
            $url,
            [
                'timeout' => self::TIMEOUT,
                'user-agent' => self::USER_AGENT,
                'limit_response_size' => self::SIZE_LIMIT,
            ]
        );

        if (is_wp_error($response)) {
            throw new ApiException($response->get_error_message(), 0, $shortUrl);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status > 299) {
            throw new ApiException('HTTP ' . $status . ' from ' . $switcher, $status, $shortUrl);
        }

        $body = wp_remote_retrieve_body($response);
        if (trim($body) === '') {
            throw new ApiException('Empty response from ' . $switcher, $status, $shortUrl);
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            $reason = json_last_error() !== JSON_ERROR_NONE ? ': ' . json_last_error_msg() : ': not an array or object';
            throw new ApiException('Invalid JSON from ' . $switcher . $reason, $status, $shortUrl);
        }

        return $data;
    }
}
