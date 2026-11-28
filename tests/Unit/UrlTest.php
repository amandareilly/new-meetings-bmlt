<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\Url;
use PHPUnit\Framework\TestCase;

class UrlTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public function rootProvider(): array
    {
        return [
            'trailing slash' => ['https://bmlt.wszf.org/main_server/', 'https://bmlt.wszf.org/main_server'],
            'index.php' => ['https://bmlt.wszf.org/main_server/index.php', 'https://bmlt.wszf.org/main_server'],
            'already normal' => ['https://bmlt.wszf.org/main_server', 'https://bmlt.wszf.org/main_server'],
            'many slashes' => ['https://bmlt.wszf.org/main_server///', 'https://bmlt.wszf.org/main_server'],
            'any php file' => ['https://example.org/bmlt/server.php', 'https://example.org/bmlt'],
            'only the last file' => ['https://example.org/a.php/b/index.php', 'https://example.org/a.php/b'],
            'host only with slash' => ['https://example.org/', 'https://example.org'],
            'port kept' => ['http://example.org:8080/main_server/', 'http://example.org:8080/main_server'],
            'query string kept' => ['https://example.org/main_server?x=1', 'https://example.org/main_server?x=1'],
            'empty' => ['', ''],
        ];
    }

    /**
     * Crouton computes untrailingslashit(preg_replace('/^(.*)\/(.*php)$/', '$1', $root)) in
     * includes/TableOptions.php:94,123. Expected values are what that expression gives.
     *
     * @dataProvider rootProvider
     */
    public function test_normalise_matches_crouton(string $in, string $expected): void
    {
        $this->assertSame($expected, Url::normaliseRoot($in));
        $this->assertSame($expected, rtrim((string) preg_replace('/^(.*)\/(.*php)$/', '$1', $in), '/\\'));
    }

    public function test_normalise_is_idempotent(): void
    {
        foreach ($this->rootProvider() as [$in]) {
            $once = Url::normaliseRoot($in);
            $this->assertSame($once, Url::normaliseRoot($once), $in);
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public function httpProvider(): array
    {
        return [
            'https' => ['https://bmlt.wszf.org/main_server', true],
            'http with port' => ['http://example.org:8080/x', true],
            'upper case scheme' => ['HTTPS://EXAMPLE.ORG', true],
            'ftp' => ['ftp://example.org/x', false],
            'javascript' => ['javascript:alert(1)', false],
            'file' => ['file:///etc/passwd', false],
            'scheme relative' => ['//example.org/x', false],
            'no scheme' => ['example.org/main_server', false],
            'no host' => ['https://', false],
            'whitespace' => ['https://exa mple.org', false],
            'empty' => ['', false],
        ];
    }

    /**
     * @dataProvider httpProvider
     */
    public function test_is_http_url(string $url, bool $expected): void
    {
        $this->assertSame($expected, Url::isHttpUrl($url));
    }

    public function test_api_url_scalars(): void
    {
        $this->assertSame(
            'https://x.org/main_server/client_interface/json/?switcher=GetChanges&start_date=2026-10-14&service_body_id=1155',
            Url::api('https://x.org/main_server', 'GetChanges', ['start_date' => '2026-10-14', 'service_body_id' => 1155])
        );
        $this->assertSame(
            'https://x.org/main_server/client_interface/json/?switcher=GetServerInfo',
            Url::api('https://x.org/main_server/', 'GetServerInfo')
        );
    }

    public function test_api_url_writes_brackets_as_percent_encoded(): void
    {
        $this->assertSame(
            'https://x.org/s/client_interface/json/?switcher=GetSearchResults&meeting_ids%5B%5D=1&meeting_ids%5B%5D=2',
            Url::api('https://x.org/s', 'GetSearchResults', ['meeting_ids[]' => [1, 2]])
        );
        // An array under a key without "[]" gets the suffix.
        $this->assertSame(
            'https://x.org/s/client_interface/json/?switcher=GetSearchResults&services%5B%5D=1155&services%5B%5D=2001&recursive=1',
            Url::api('https://x.org/s', 'GetSearchResults', ['services' => [1155, 2001], 'recursive' => 1])
        );
    }

    public function test_api_url_encodes_values_and_drops_nulls(): void
    {
        $url = Url::api('https://x.org/s', 'GetChanges', ['a' => 'x y&z=1', 'b' => null, 'c' => true, 'd' => false, 'e' => [], 'f' => 0]);
        $this->assertSame('https://x.org/s/client_interface/json/?switcher=GetChanges&a=x%20y%26z%3D1&c=1&d=0&f=0', $url);
    }
}
