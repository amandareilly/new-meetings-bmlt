<?php

namespace NewMeetings\Tests;

use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The captured fixtures live in a public repo: they must be complete, scrubbed and self-consistent.
 */
class FixturesTest extends TestCase
{
    /**
     * Every captured JSON file except the call log, relative to tests/fixtures/live.
     *
     * @return array<int, string>
     */
    private function liveFiles(): array
    {
        $base = Fixtures::path('live');
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = substr($file->getPathname(), strlen($base) + 1);
            if (preg_match('/\.json(\.gz)?$/', $rel) === 1) {
                $files[] = $rel;
            }
        }
        sort($files);

        return $files;
    }

    public function test_scrubbed_and_meta_present(): void
    {
        $meta = Fixtures::meta();
        foreach (['captured_at', 'window_start', 'day_d', 'start_date', 'root', 'region', 'area', 'days', 'changes_per_meeting'] as $key) {
            $this->assertArrayHasKey($key, $meta, '_meta.json ' . $key);
        }
        $this->assertArrayHasKey('aggregator_root', $meta);

        $files = $this->liveFiles();
        $this->assertGreaterThan(20, count($files), 'the live fixtures are present');

        $userNames = 0;
        foreach ($files as $rel) {
            $this->walk(Fixtures::raw('live/' . $rel), $rel, $userNames);
        }
        $this->assertGreaterThan(100, $userNames, 'user_name appears in the change records, so the scrub check is not vacuous');
    }

    /**
     * @param mixed $node
     */
    private function walk($node, string $file, int &$userNames): void
    {
        if (!is_array($node)) {
            if (is_string($node)) {
                $stripped = str_replace('redacted@example.org', '', $node);
                $this->assertSame(0, preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $stripped), $file . ': an email address is left in the fixture');
            }

            return;
        }
        foreach ($node as $key => $value) {
            if ($key === 'user_name') {
                $userNames++;
                $this->assertSame('redacted', $value, $file . ': user_name');
            }
            if (is_string($key) && preg_match('/^contact_/', $key) === 1 && is_string($value) && $value !== '') {
                $this->assertTrue($value === 'redacted' || strpos($value, '***') === 0, $file . ': ' . $key . ' is not scrubbed');
            }
            if ($key === 'email_contact' && $value !== '') {
                $this->assertSame('redacted@example.org', $value, $file . ': email_contact');
            }
            $this->walk($value, $file, $userNames);
        }
    }

    public function test_meta_is_self_consistent(): void
    {
        $meta = Fixtures::meta();
        $this->assertIsInt($meta['captured_at']);
        $this->assertSame($meta['captured_at'] - $meta['days'] * 86400, $meta['window_start']);
        $this->assertSame(gmdate('Y-m-d', $meta['window_start']), $meta['day_d'], 'D is the UTC day the window starts on');
        $this->assertSame(gmdate('Y-m-d', $meta['window_start'] - 86400), $meta['start_date'], 'start_date is D - 1');
        $this->assertSame($meta['changes_per_meeting'], Fixtures::load('live/server-info.json')[0]['changesPerMeeting']);
    }

    public function test_the_capture_set_is_complete(): void
    {
        foreach (
            [
                'server-info.json', 'service-bodies.json', 'changes-window-1155.json', 'changes-window-1163.json', 'bootstrap.json.gz',
                'end-date-day.json', 'ids-1155-all.json', 'ids-1155-published.json', 'search-candidates.json', 'restores.json',
                '_candidates.json', '_calls.tsv', 'history/named-19116.json', 'history/named-21028.json', 'history/named-21479.json',
                'history/named-21480.json', 'history/moved-19116-in-1163.json', 'history/moved-19116-in-1158.json',
            ] as $name
        ) {
            $this->assertTrue(Fixtures::exists('live/' . $name), 'live/' . $name);
        }
    }

    public function test_api_shapes_the_plan_relies_on(): void
    {
        // Delta S4: GetChanges is a bare list. Delta S2: every scalar is a string.
        $window = Fixtures::load('live/changes-window-1155.json');
        $this->assertSame(range(0, count($window) - 1), array_keys($window));
        foreach ($window as $record) {
            unset($record['json_data']);
            foreach ($record as $key => $value) {
                $this->assertIsString($value, $key);
            }
        }

        // The root body's parent_id is "" or "0" (wszf sends "0"; both mean no parent, Delta S1).
        $roots = array_filter(Fixtures::load('live/service-bodies.json'), static fn (array $b): bool => in_array($b['parent_id'], ['', '0'], true));
        $this->assertNotEmpty($roots);

        // An unbounded-looking capture must be bounded by end_date: the bootstrap stops at D - 1.
        $boot = Fixtures::load('live/bootstrap.json.gz');
        $this->assertNotEmpty($boot);
        $this->assertLessThan(strtotime(Fixtures::meta()['day_d'] . ' UTC'), max(array_map('intval', array_column($boot, 'date_int'))));
    }
}
