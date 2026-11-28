<?php

namespace NewMeetings\Tests;

use NewMeetings\Contracts\Clock;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Wp\SystemClock;
use PHPUnit\Framework\TestCase;

class ClockTest extends TestCase
{
    public function test_fixed_clock_only_moves_when_told(): void
    {
        $clock = new FixedClock(1000);
        $this->assertInstanceOf(Clock::class, $clock);
        $this->assertSame(1000, $clock->now());
        $this->assertSame(1000, $clock->now());

        $clock->advance(30);
        $this->assertSame(1030, $clock->now());

        $clock->set(5);
        $this->assertSame(5, $clock->now());
    }

    public function test_fixed_clock_at_capture_uses_meta(): void
    {
        $meta = Fixtures::meta();

        $this->assertSame((int) $meta['captured_at'], FixedClock::atCapture()->now());
        $this->assertSame(
            gmdate('Y-m-d', (int) $meta['window_start']),
            $meta['day_d'],
            'day_d is the UTC day the window starts on'
        );
    }

    public function test_system_clock_is_the_current_time(): void
    {
        $clock = new SystemClock();
        $this->assertInstanceOf(Clock::class, $clock);

        $before = time();
        $now = $clock->now();
        $after = time();

        $this->assertGreaterThanOrEqual($before, $now);
        $this->assertLessThanOrEqual($after, $now);
    }
}
