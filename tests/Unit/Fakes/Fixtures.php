<?php

namespace NewMeetings\Tests\Fakes;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Loads fixtures from tests/fixtures.
 *
 *  - live/…     files captured from the root server by bin/capture-fixtures.sh (a ".gz" file is decompressed)
 *  - derived/…  files built by bin/build-fixtures.php: {"_derived": {...}, "response": <API body>};
 *               load() returns the "response" part, raw() returns the whole file
 */
final class Fixtures
{
    public static function dir(): string
    {
        return dirname(__DIR__, 2) . '/fixtures';
    }

    public static function path(string $relative): string
    {
        return self::dir() . '/' . $relative;
    }

    public static function exists(string $relative): bool
    {
        return is_file(self::path($relative));
    }

    /**
     * The API body a fixture stands for.
     *
     * @return array<mixed>
     */
    public static function load(string $relative): array
    {
        $data = self::raw($relative);
        if (strpos($relative, 'derived/') === 0) {
            if (!array_key_exists('response', $data) || !isset($data['_derived'])) {
                throw new RuntimeException($relative . ' is not a derived fixture ("_derived" and "response" keys).');
            }

            return $data['response'];
        }

        return $data;
    }

    /**
     * The decoded file as stored.
     *
     * @return array<mixed>
     */
    public static function raw(string $relative): array
    {
        if (!self::exists($relative)) {
            throw new RuntimeException('Missing fixture: ' . $relative);
        }
        $text = (string) file_get_contents(self::path($relative));
        if (substr($relative, -3) === '.gz') {
            $text = (string) gzdecode($text);
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new RuntimeException('Fixture is not JSON: ' . $relative);
        }

        return $data;
    }

    /**
     * Load a live fixture, or skip the calling test when it has not been captured.
     *
     * @return array<mixed>
     */
    public static function liveOrSkip(TestCase $test, string $name): array
    {
        if (!self::exists('live/' . $name)) {
            $test->markTestSkipped('needs live fixture: ' . $name);
        }

        return self::load('live/' . $name);
    }

    /**
     * tests/fixtures/live/_meta.json
     *
     * @return array<string, mixed>
     */
    public static function meta(): array
    {
        return self::raw('live/_meta.json');
    }

    public static function capturedAt(): int
    {
        return (int) self::meta()['captured_at'];
    }

    /**
     * The date range a live file was captured with, from _calls.tsv: ['start' => 'Y-m-d'|null, 'end' => 'Y-m-d'|null].
     * Null for a file that is not listed there.
     *
     * @return array{start: ?string, end: ?string}|null
     */
    public static function coverage(string $relative): ?array
    {
        $file = preg_replace('/^live\//', '', $relative);
        $file = preg_replace('/\.gz$/', '', (string) $file);
        $log = self::path('live/_calls.tsv');
        if (!is_file($log)) {
            return null;
        }
        $found = null;
        foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $cols = explode("\t", $line);
            if (count($cols) >= 5 && $cols[0] === $file) {
                $found = $cols[4];
            }
        }
        if ($found === null) {
            return null;
        }
        parse_str((string) parse_url($found, PHP_URL_QUERY), $query);

        return [
            'start' => isset($query['start_date']) ? (string) $query['start_date'] : null,
            'end' => isset($query['end_date']) ? (string) $query['end_date'] : null,
        ];
    }
}
