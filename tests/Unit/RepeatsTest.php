<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\NewMeeting;
use NewMeetings\Core\Repeats;
use PHPUnit\Framework\TestCase;

class RepeatsTest extends TestCase
{
    private const TS = 1796600000;

    /**
     * @param array<string, string> $over
     */
    private function meeting(int $id, int $day, array $over = [], int $ts = self::TS): NewMeeting
    {
        return new NewMeeting($id, $ts, $over + [
            'id_bigint' => (string) $id, 'service_body_bigint' => '1165', 'weekday_tinyint' => (string) $day, 'venue_type' => '1',
            'meeting_name' => 'Sunset Group', 'start_time' => '17:00:00', 'duration_time' => '01:00:00', 'location_text' => 'Hall',
            'location_street' => '100 Example St', 'location_municipality' => 'Example City', 'virtual_meeting_link' => '', 'phone_meeting_number' => '',
        ]);
    }

    /**
     * @param NewMeeting[] $meetings
     *
     * @return int[][] The IDs of each group.
     */
    private function groups(array $meetings): array
    {
        return array_map(
            static fn (NewMeeting $m): array => array_map(static fn (NewMeeting $x): int => $x->id(), $m->members()),
            Repeats::combine($meetings)
        );
    }

    public function test_seven_days_are_one_meeting_in_place(): void
    {
        $other = $this->meeting(50, 5, ['meeting_name' => 'Other Group']);
        $days = array_map(fn (int $d): NewMeeting => $this->meeting(100 + $d, $d), range(1, 7));

        $this->assertSame([[50], range(101, 107)], $this->groups(array_merge([$other], $days)));
        $this->assertSame([range(101, 107), [50]], $this->groups(array_merge($days, [$other])));
        $this->assertSame([], Repeats::combine([]));
    }

    public function test_typing_and_formats_do_not_matter(): void
    {
        $this->assertSame([[1, 2, 3]], $this->groups([
            $this->meeting(1, 1),
            $this->meeting(2, 2, ['meeting_name' => ' sunset  GROUP ', 'location_street' => '100  EXAMPLE St', 'formats' => 'O,CL', 'comments' => 'Speaker']),
            $this->meeting(3, 3, ['location_text' => 'Hall, back door']),
        ]));
        $zoom = ['venue_type' => '2', 'location_street' => '', 'location_text' => '', 'virtual_meeting_link' => 'https://zoom.us/j/880 41'];
        $this->assertSame([[1, 2]], $this->groups([$this->meeting(1, 1, $zoom), $this->meeting(2, 2, ['virtual_meeting_link' => 'https://zoom.us/j/88041'] + $zoom)]));
    }

    /**
     * @dataProvider differences
     *
     * @param array<string, string> $over
     */
    public function test_real_differences_stay_apart(array $over): void
    {
        $this->assertSame([[1], [2]], $this->groups([$this->meeting(1, 1), $this->meeting(2, 2, $over)]));
    }

    /**
     * @return array<string, array<int, array<string, string>>>
     */
    public static function differences(): array
    {
        return [
            'name' => [['meeting_name' => 'Sunset']],
            'time' => [['start_time' => '18:00:00']],
            'length' => [['duration_time' => '01:30:00']],
            'street' => [['location_street' => '1 Main St']],
            'city' => [['location_municipality' => 'Other City']],
            'venue type' => [['venue_type' => '3']],
            'online link' => [['virtual_meeting_link' => 'https://zoom.us/j/1']],
            'phone' => [['phone_meeting_number' => '619-555-0100']],
            'service body' => [['service_body_bigint' => '1']],
            'no weekday' => [['weekday_tinyint' => '']],
        ];
    }

    public function test_more_than_a_week_apart_stay_apart(): void
    {
        $this->assertSame([[1, 2], [3]], $this->groups([
            $this->meeting(1, 1), $this->meeting(2, 2, [], self::TS - Repeats::MAX_GAP), $this->meeting(3, 3, [], self::TS - Repeats::MAX_GAP - 1),
        ]));
    }

    public function test_the_same_day_twice_stays_apart(): void
    {
        $this->assertSame([[1, 3], [2]], $this->groups([$this->meeting(1, 4), $this->meeting(2, 4), $this->meeting(3, 5)]));
    }

    public function test_nothing_to_compare_stays_apart(): void
    {
        $none = ['location_street' => '', 'location_text' => ''];
        $this->assertSame([[1], [2]], $this->groups([$this->meeting(1, 1, $none), $this->meeting(2, 2, $none)]));
    }

    public function test_members_are_not_stored(): void
    {
        $one = Repeats::combine([$this->meeting(1, 1), $this->meeting(2, 2)])[0];
        $this->assertSame($this->meeting(1, 1)->toArray(), $one->toArray());
        $this->assertCount(1, NewMeeting::fromArray($one->toArray())->members());
    }
}
