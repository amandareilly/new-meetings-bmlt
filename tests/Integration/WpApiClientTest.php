<?php
/**
 * WpApiClient on WordPress's HTTP API: request arguments, error mapping and the unmocked URL guard.
 *
 * Mocks via pre_http_request bypass wp_safe_remote_get's URL check (class-wp-http.php), so the refusal
 * tests run unmocked: the check happens before any socket is opened (Delta N9).
 */

use NewMeetings\Core\ApiException;
use NewMeetings\Wp\WpApiClient;

class WpApiClientTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        \NewMeetings\Wp\Services::reset();
    }

    private const ROOT = 'https://bmlt.wszf.org/main_server';

    /**
     * Answer every HTTP request with $respond($url, $args): an array response, a WP_Error or false.
     */
    private function mock_http(callable $respond): void
    {
        add_filter(
            'pre_http_request',
            static function ($pre, $args, $url) use ($respond) {
                return $respond($url, $args);
            },
            10,
            3
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function response(int $code, string $body): array
    {
        return [
            'headers' => [],
            'body' => $body,
            'response' => ['code' => $code, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
    }

    private function live(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/live/' . $name);
    }

    public function test_request_args(): void
    {
        $captured = [];
        $this->mock_http(function (string $url, array $args) use (&$captured) {
            $captured = ['url' => $url, 'args' => $args];

            return $this->response(200, $this->live('server-info.json'));
        });

        $data = (new WpApiClient())->get(self::ROOT, 'GetServerInfo', []);

        $this->assertSame(json_decode($this->live('server-info.json'), true), $data);
        $this->assertSame(self::ROOT . '/client_interface/json/?switcher=GetServerInfo', $captured['url']);
        $this->assertSame('GET', $captured['args']['method']);
        $this->assertTrue($captured['args']['reject_unsafe_urls'], 'wp_safe_remote_get, not wp_remote_get');
        $this->assertSame(5, $captured['args']['timeout']);
        $this->assertSame('Mozilla/5.0 (compatible) +NewMeetingsBMLT', $captured['args']['user-agent']);
        $this->assertSame(4194304, $captured['args']['limit_response_size']);
    }

    public function test_url_carries_params_with_brackets_encoded(): void
    {
        $url = '';
        $this->mock_http(function (string $requested) use (&$url) {
            $url = $requested;

            return $this->response(200, '[]');
        });

        (new WpApiClient())->get(self::ROOT, 'GetSearchResults', ['meeting_ids[]' => [21480, 21479], 'advanced_published' => 0]);

        $this->assertSame(
            self::ROOT . '/client_interface/json/?switcher=GetSearchResults&meeting_ids%5B%5D=21480&meeting_ids%5B%5D=21479&advanced_published=0',
            $url
        );
    }

    public function test_decodes_arrays_and_objects(): void
    {
        $this->mock_http(fn () => $this->response(200, '{"data":[]}'));
        $this->assertSame(['data' => []], (new WpApiClient())->get(self::ROOT, 'GetChanges', ['meeting_id' => 1]));

        $this->mock_http(fn () => $this->response(200, '[]'));
        $this->assertSame([], (new WpApiClient())->get(self::ROOT, 'GetChanges', ['meeting_id' => 1]));
    }

    /**
     * @return array<string, array{string}>
     */
    public function refusedUrlProvider(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/main_server'],
            'localhost' => ['http://localhost/main_server'],
            'private 10.x' => ['http://10.0.0.1/main_server'],
            'private 192.168.x' => ['http://192.168.1.10/main_server'],
            'port 8443' => ['https://example.org:8443/main_server'],
        ];
    }

    /**
     * @dataProvider refusedUrlProvider
     */
    public function test_loopback_and_private_refused_unmocked(string $root): void
    {
        try {
            (new WpApiClient())->get($root, 'GetServerInfo', []);
            $this->fail('wp_safe_remote_get should refuse ' . $root);
        } catch (ApiException $e) {
            $this->assertSame(0, $e->getHttpStatus());
            $this->assertStringContainsString('valid URL', $e->getMessage(), 'refused by wp_http_validate_url, before any socket');
            $this->assertSame($root . '/client_interface/json/?switcher=GetServerInfo', $e->getUrl());
        }
    }

    public function test_timeout_wp_error_raises(): void
    {
        $this->mock_http(fn () => new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds'));

        try {
            (new WpApiClient())->get(self::ROOT, 'GetChanges', ['start_date' => '2026-10-14', 'service_body_id' => 1155]);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertStringContainsString('cURL error 28', $e->getMessage());
            $this->assertSame(0, $e->getHttpStatus());
            // The URL names the switcher but carries no query string noise.
            $this->assertSame(self::ROOT . '/client_interface/json/?switcher=GetChanges', $e->getUrl());
        }
    }

    public function test_http_500_raises(): void
    {
        $this->mock_http(fn () => $this->response(500, 'Internal Server Error'));

        try {
            (new WpApiClient())->get(self::ROOT, 'GetChanges', ['start_date' => '2026-10-14']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(500, $e->getHttpStatus());
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public function errorStatusProvider(): array
    {
        return ['301' => [301], '403' => [403], '404' => [404], '422' => [422], '503' => [503]];
    }

    /**
     * @dataProvider errorStatusProvider
     */
    public function test_non_2xx_raises(int $status): void
    {
        $this->mock_http(fn () => $this->response($status, '[]'));

        $this->expectException(ApiException::class);
        (new WpApiClient())->get(self::ROOT, 'GetServerInfo', []);
    }

    public function test_invalid_json_raises(): void
    {
        $this->mock_http(fn () => $this->response(200, '<html>Maintenance</html>'));

        try {
            (new WpApiClient())->get(self::ROOT, 'GetServerInfo', []);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertStringContainsString('Invalid JSON', $e->getMessage());
            $this->assertSame(200, $e->getHttpStatus());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public function notAnArrayProvider(): array
    {
        return ['null' => ['null'], 'number' => ['42'], 'string' => ['"ok"'], 'true' => ['true']];
    }

    /**
     * @dataProvider notAnArrayProvider
     */
    public function test_json_that_is_not_an_array_or_object_raises(string $body): void
    {
        $this->mock_http(fn () => $this->response(200, $body));

        $this->expectException(ApiException::class);
        (new WpApiClient())->get(self::ROOT, 'GetServerInfo', []);
    }

    public function test_empty_body_raises(): void
    {
        foreach (['', "  \n"] as $body) {
            $this->mock_http(fn () => $this->response(200, $body));

            try {
                (new WpApiClient())->get(self::ROOT, 'GetServerInfo', []);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertStringContainsString('Empty response', $e->getMessage());
            }
            remove_all_filters('pre_http_request');
        }
    }
}
