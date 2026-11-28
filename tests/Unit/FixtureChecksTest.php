<?php

namespace NewMeetings\Tests;

use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * bin/fixture-checks.php prints the capture script's "checks" block from the committed fixtures.
 * The test checks the block's shape, not the numbers, so a deliberate re-capture does not break it.
 */
class FixtureChecksTest extends TestCase
{
    public function test_prints_every_check_line_without_network(): void
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/fixture-checks.php') . ' 2>&1';
        exec($cmd, $lines, $status);
        $out = implode("\n", $lines);

        $this->assertSame(0, $status, $out);
        foreach (
            [
                'GetChanges envelope (expect array):', 'changesPerMeeting:', 'aggregator_mode_enabled type (wszf):', 'bodies with no parent:',
                'scalar types in change records:', 'scalar types in search results:', 'end_date day covers (UTC):',
                'bootstrap max id / records:', 'region ids all / published:', 'candidate events / meetings:', 'meetings with >= 2 events:',
                'truncated in window:', 'restore found:', 'records missing a published flag:', 'UTC hour histogram (bootstrap):',
                'captured_at (_meta.json):', '== also noted',
            ] as $label
        ) {
            $this->assertStringContainsString($label, $out);
        }
        $this->assertStringContainsString(gmdate('Y-m-d H:i:s', Fixtures::capturedAt()) . ' UTC', $out, 'times come from _meta.json');
        $this->assertStringContainsString('matches _candidates.json:', $out);
        $this->assertStringNotContainsString('NO' . PHP_EOL, $out . PHP_EOL, 'the recomputed candidates agree with _candidates.json');
    }
}
