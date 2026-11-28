<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\ServiceBodyTree;
use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;

class ServiceBodyTreeTest extends TestCase
{
    private function live(): ServiceBodyTree
    {
        return ServiceBodyTree::fromApi(Fixtures::load('live/service-bodies.json'));
    }

    public function test_area_maps_to_region_1155(): void
    {
        $tree = $this->live();

        $this->assertSame(1155, $tree->queryBodyFor(1163));
        $this->assertSame(1155, $tree->queryBodyFor(1157));
        $this->assertSame('South East Barrio Area', $tree->name(1163));
        $this->assertSame(1190, $tree->queryBodyFor(1133));   // CAN Area sits under the Arizona Region
    }

    public function test_rs_itself(): void
    {
        $this->assertSame(1155, $this->live()->queryBodyFor(1155));
        $this->assertSame(1190, $this->live()->queryBodyFor(1190));
    }

    public function test_no_rs_ancestor_self(): void
    {
        $tree = $this->live();

        $this->assertSame(1, $tree->queryBodyFor(1));          // the zone (ZF) has no RS above it
        $this->assertSame(99999, $tree->queryBodyFor(99999));  // unknown body
        $tree = ServiceBodyTree::fromApi([
            ['id' => '1', 'parent_id' => '0', 'type' => 'ZF'],
            ['id' => '5', 'parent_id' => '1', 'type' => 'AS'],
            ['id' => '6', 'parent_id' => '5', 'type' => 'MA'],
        ]);
        $this->assertSame(6, $tree->queryBodyFor(6));
        $this->assertSame(5, $tree->queryBodyFor(5));
    }

    public function test_root_parent_zero(): void
    {
        // wszf sends "0" for the root (Delta S1 assumed "").
        $this->assertSame('0', Fixtures::load('live/service-bodies.json')[0]['parent_id']);
        $this->assertSame(0, $this->live()->parentOf(1));
        $this->assertSame(1, $this->live()->parentOf(1155));
    }

    public function test_root_parent_empty_string(): void
    {
        $tree = ServiceBodyTree::fromApi(Fixtures::load('derived/bodies-root-empty-parent.json'));

        $this->assertSame(0, $tree->parentOf(1));
        $this->assertSame(1155, $tree->queryBodyFor(1163));
        $this->assertSame(1, $tree->queryBodyFor(1));
        $this->assertSame($this->live()->expand([1], true), $tree->expand([1], true));
    }

    public function test_multiple_services_multiple_query_bodies(): void
    {
        $tree = ServiceBodyTree::fromApi(Fixtures::load('derived/bodies-two-regions.json'));

        $this->assertSame([1155, 2001], $tree->queryBodiesFor([1163, 2002, 1157, 2003]));
        $this->assertSame([1155], $tree->queryBodiesFor([1155, 1163]));
        $this->assertSame([1155, 2001, 1], $tree->queryBodiesFor([1157, 2001, 1]));
        $this->assertSame([2001, 2002, 2003], $tree->expand([2001], true));
    }

    public function test_expand_recursive(): void
    {
        $tree = $this->live();

        $this->assertSame([1155, 1156, 1157, 1158, 1159, 1161, 1162, 1163, 1164, 1165], $tree->expand([1155], true));
        $this->assertSame([1155], $tree->expand([1155], false));
        $this->assertSame([1157, 1163], $tree->expand([1163, 1157, 1163], false));
        $this->assertSame([1157, 1163], $tree->expand([1163, 1157], true));   // areas have no children here
        $this->assertSame(125, count($tree->expand([1], true)));               // the zone covers every body
        $this->assertSame([99999], $tree->expand([99999], true));
    }

    public function test_cycle_guard(): void
    {
        $tree = ServiceBodyTree::fromApi([
            ['id' => '10', 'parent_id' => '11', 'type' => 'AS'],
            ['id' => '11', 'parent_id' => '10', 'type' => 'AS'],
            ['id' => '12', 'parent_id' => '12', 'type' => 'AS'],   // its own parent
            ['id' => '13', 'parent_id' => '11', 'type' => 'AS'],
        ]);

        $this->assertSame(10, $tree->queryBodyFor(10));
        $this->assertSame(13, $tree->queryBodyFor(13));
        $this->assertSame(12, $tree->queryBodyFor(12));
        $this->assertSame([10, 11, 13], $tree->expand([10], true));
        $this->assertSame([12], $tree->expand([12], true));
    }

    public function test_bad_rows_skipped(): void
    {
        $tree = ServiceBodyTree::fromApi([
            'junk',
            ['id' => 'abc', 'parent_id' => '0', 'type' => 'RS'],
            ['id' => '7', 'parent_id' => '0', 'type' => 'rs'],   // type compared case-insensitively
            ['id' => '8', 'parent_id' => '7', 'type' => 'AS'],
        ]);

        $this->assertTrue($tree->has(7));
        $this->assertFalse($tree->has(0));
        $this->assertSame(7, $tree->queryBodyFor(8));
    }
}
