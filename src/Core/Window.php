<?php

namespace NewMeetings\Core;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Window math, all in UTC (the root server's days are UTC days).
 *
 * For "now" and a window of N days:
 *
 *  - start      = now - N days, to the second: the exact window filter on date_int;
 *  - D          = the UTC day start falls on;
 *  - D - 1      = GetChanges start_date (the server returns whole UTC days, so a day earlier is the safe
 *                 bound) and the watermark day whose entry gives the earliest new ID;
 *  - bootstrap  = whole-server GetChanges from D - 30 to D - 1 (end_date covers through 23:59:59).
 *
 * Nothing here reads the clock: "now" comes from Contracts\Clock.
 */
class Window
{
    public const DAY = 86400;

    /** Days before D - 1 that the bootstrap call starts: start_date = D - 30. */
    public const BOOTSTRAP_DAYS = 30;

    private int $now;
    private int $days;

    public function __construct(int $now, int $days)
    {
        if ($days < 1) {
            throw new InvalidArgumentException('A window needs at least one day.');
        }
        $this->now = $now;
        $this->days = $days;
    }

    public function now(): int
    {
        return $this->now;
    }

    public function days(): int
    {
        return $this->days;
    }

    /**
     * Exact window start: records with date_int >= start() are inside.
     */
    public function start(): int
    {
        return $this->now - $this->days * self::DAY;
    }

    /**
     * D, the UTC day the window starts on (Y-m-d).
     */
    public function startDay(): string
    {
        return self::dayOf($this->start());
    }

    /**
     * GetChanges start_date for the window call: D - 1.
     */
    public function changesStartDate(): string
    {
        return self::addDays($this->startDay(), -1);
    }

    /**
     * The watermark day whose entry gives the earliest new ID: D - 1.
     */
    public function boundaryDay(): string
    {
        return self::addDays($this->startDay(), -1);
    }

    /**
     * The last second of D - 1 (23:59:59 UTC): the last second the bootstrap's end_date covers.
     */
    public function boundaryEnd(): int
    {
        return self::dayStart($this->startDay()) - 1;
    }

    /**
     * Bootstrap GetChanges range: [start_date, end_date] = [D - 30, D - 1].
     *
     * @return array{0: string, 1: string}
     */
    public function bootstrapRange(): array
    {
        return [self::addDays($this->startDay(), -self::BOOTSTRAP_DAYS), $this->boundaryDay()];
    }

    /**
     * Today, as a UTC day (Y-m-d): the watermark day this refresh records.
     */
    public function today(): string
    {
        return self::dayOf($this->now);
    }

    /**
     * The UTC day (Y-m-d) of a Unix time.
     */
    public static function dayOf(int $ts): string
    {
        return gmdate('Y-m-d', $ts);
    }

    /**
     * 00:00:00 UTC of a Y-m-d day.
     *
     * @throws InvalidArgumentException When $day is not a valid Y-m-d date.
     */
    public static function dayStart(string $day): int
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $day) {
            throw new InvalidArgumentException('Not a Y-m-d day: ' . $day);
        }

        return $date->getTimestamp();
    }

    /**
     * $day plus $n days (negative to go back).
     */
    public static function addDays(string $day, int $n): string
    {
        return self::dayOf(self::dayStart($day) + $n * self::DAY);
    }

    /**
     * The start of the dormancy period for a publish at $publishTs: the same UTC time of day, $months
     * calendar months earlier. When that month is shorter, the day clamps to its last day
     * (2027-03-31 minus 1 month is 2027-02-28, not March 3, which is what DateTime::modify gives).
     *
     * A meeting whose last record showing it published is older than this was unpublished for longer than
     * the dormancy period.
     *
     * @throws InvalidArgumentException When $months is negative.
     */
    public static function dormancyStart(int $publishTs, int $months): int
    {
        if ($months < 0) {
            throw new InvalidArgumentException('The dormancy period cannot be negative.');
        }
        $day = self::dayOf($publishTs);
        $timeOfDay = $publishTs - self::dayStart($day);

        [$y, $m, $d] = array_map('intval', explode('-', $day));
        $index = $y * 12 + ($m - 1) - $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $first = sprintf('%04d-%02d-01', $year, $month);
        $lastDay = (int) gmdate('t', self::dayStart($first));

        return self::dayStart(sprintf('%04d-%02d-%02d', $year, $month, min($d, $lastDay))) + $timeOfDay;
    }

    /**
     * GetChanges start_date for a republish lookup: the UTC day of dormancyStart(). The server returns that
     * whole day, so the response can start up to a day early; RepublishCheck::evaluate() drops the extra
     * records with the exact dormancyStart().
     */
    public static function dormancyStartDate(int $publishTs, int $months): string
    {
        return self::dayOf(self::dormancyStart($publishTs, $months));
    }
}
