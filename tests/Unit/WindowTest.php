<?php

namespace NewMeetings\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use NewMeetings\Core\Window;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;

class WindowTest extends TestCase
{
    private static function utc(string $when): int
    {
        return (new DateTimeImmutable($when, new DateTimeZone('UTC')))->getTimestamp();
    }

    public function test_days_are_utc(): void
    {
        // 07:30 UTC on Nov 10 is still Nov 9 in San Diego (23:30 PST). Every day here is a UTC day.
        $now = self::utc('2026-11-10 07:30:00');
        $w = new Window($now, 30);

        $this->assertSame('2026-11-10', $w->today());
        $this->assertSame(self::utc('2026-10-11 07:30:00'), $w->start());
        $this->assertSame('2026-10-11', $w->startDay());
        $this->assertSame('2026-10-10', $w->changesStartDate());
        $this->assertSame('2026-10-10', $w->boundaryDay());
        $this->assertSame(self::utc('2026-10-10 23:59:59'), $w->boundaryEnd());

        // One second before midnight UTC is still the earlier day.
        $late = new Window(self::utc('2026-11-10 23:59:59'), 30);
        $this->assertSame('2026-11-10', $late->today());
        $this->assertSame('2026-10-11', $late->startDay());
        $this->assertSame('2026-10-12', (new Window(self::utc('2026-11-11 00:00:00'), 30))->startDay());
    }

    public function test_changes_start_is_d_minus_1(): void
    {
        $meta = Fixtures::meta();
        $w = new Window(FixedClock::atCapture()->now(), (int) $meta['days']);

        $this->assertSame((int) $meta['window_start'], $w->start());
        $this->assertSame($meta['day_d'], $w->startDay());            // 2026-10-15
        $this->assertSame($meta['start_date'], $w->changesStartDate()); // 2026-10-14, what the capture asked for
        $this->assertSame('2026-11-14', $w->today());
    }

    public function test_bootstrap_range(): void
    {
        $w = new Window(FixedClock::atCapture()->now(), 30);

        // Same range the capture used for live/bootstrap.json (start_date=2026-09-15&end_date=2026-10-14).
        $this->assertSame(['2026-09-15', '2026-10-14'], $w->bootstrapRange());
        $this->assertSame(Fixtures::coverage('live/bootstrap.json'), ['start' => '2026-09-15', 'end' => '2026-10-14']);

        $short = new Window(self::utc('2026-03-02 12:00:00'), 1);   // D = Mar 1, across February
        $this->assertSame(['2026-01-30', '2026-02-28'], $short->bootstrapRange());
    }

    public function test_dormancy_start_clamps_month_end(): void
    {
        $cases = [
            ['2027-03-31 10:00:00', 1, '2027-02-28 10:00:00'],
            ['2028-03-31 10:00:00', 1, '2028-02-29 10:00:00'],   // leap year
            ['2028-02-29 06:15:00', 12, '2027-02-28 06:15:00'],
            ['2026-11-14 20:55:30', 12, '2025-11-14 20:55:30'],
            ['2027-01-15 00:00:00', 13, '2025-12-15 00:00:00'],   // across two year boundaries
            ['2026-10-31 23:59:59', 6, '2026-04-30 23:59:59'],
            ['2026-05-31 08:00:00', 60, '2021-05-31 08:00:00'],
            ['2026-05-31 08:00:00', 0, '2026-05-31 08:00:00'],
        ];
        foreach ($cases as [$publish, $months, $expected]) {
            $this->assertSame(gmdate('Y-m-d H:i:s', self::utc($expected)), gmdate('Y-m-d H:i:s', Window::dormancyStart(self::utc($publish), $months)), $publish . ' - ' . $months);
        }
        $this->assertSame('2027-02-28', Window::dormancyStartDate(self::utc('2027-03-31 10:00:00'), 1));
    }

    public function test_dormancy_start_date_uses_the_utc_day(): void
    {
        // Published at 02:00 UTC on Nov 1 (Oct 31 in San Diego): the lookup starts on Nov 1 a year earlier.
        $this->assertSame('2025-11-01', Window::dormancyStartDate(self::utc('2026-11-01 02:00:00'), 12));
    }

    public function test_day_helpers(): void
    {
        $this->assertSame(self::utc('2026-10-15 00:00:00'), Window::dayStart('2026-10-15'));
        $this->assertSame('2026-10-15', Window::dayOf(self::utc('2026-10-15 23:59:59')));
        $this->assertSame('2026-03-01', Window::addDays('2026-02-28', 1));
        $this->assertSame('2025-12-31', Window::addDays('2026-01-01', -1));
    }

    public function test_day_start_rejects_bad_days(): void
    {
        foreach (['2026-02-30', '2026-1-5', '', 'tomorrow'] as $bad) {
            try {
                Window::dayStart($bad);
                $this->fail('accepted ' . $bad);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Y-m-d', $e->getMessage());
            }
        }
    }

    public function test_rejects_zero_days_and_negative_dormancy(): void
    {
        try {
            new Window(1000, 0);
            $this->fail('accepted 0 days');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('one day', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        Window::dormancyStart(1000, -1);
    }
}
