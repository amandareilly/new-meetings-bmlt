<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\BmltTabsTag;
use PHPUnit\Framework\TestCase;

class BmltTabsTagTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    /**
     * The text between the opening "[" and the closing "]".
     */
    private function inner(string $tag): string
    {
        $this->assertStringStartsWith('[bmlt_tabs', $tag);
        $this->assertStringEndsWith(']', $tag);

        return substr($tag, 1, -1);
    }

    /**
     * name => value for every name="value" pair, in order.
     *
     * @return array<string, string>
     */
    private function attributes(string $tag): array
    {
        preg_match_all('/([a-z_]+)="([^"]*)"/', $this->inner($tag), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $pair) {
            $out[$pair[1]] = $pair[2];
        }

        return $out;
    }

    public function test_brackets_encoded(): void
    {
        $tag = BmltTabsTag::forList(self::ROOT, [21480, 21479, 21430], [], false);

        $this->assertSame('[bmlt_tabs custom_query="&meeting_ids%5B%5D=21480&meeting_ids%5B%5D=21479&meeting_ids%5B%5D=21430"]', $tag);
        $inner = $this->inner($tag);
        $this->assertStringNotContainsString('[', $inner);
        $this->assertStringNotContainsString(']', $inner);
        // What crouton's JS gets after TableOptions.php:102 decodes it.
        $this->assertSame('&meeting_ids[]=21480&meeting_ids[]=21479&meeting_ids[]=21430', BmltTabsTag::configQuery([21480, 21479, 21430]));
        $this->assertSame(str_replace('%5B%5D', '[]', BmltTabsTag::customQuery([5, 7])), BmltTabsTag::configQuery([5, 7]));
    }

    public function test_never_empty_custom_query(): void
    {
        foreach ([[], [0], [-4], ['abc'], ['1e3'], [null], [1.5]] as $ids) {
            foreach (['customQuery', 'configQuery'] as $method) {
                try {
                    BmltTabsTag::$method($ids);
                    $this->fail($method . ' accepted ' . json_encode($ids));
                } catch (\InvalidArgumentException $e) {
                    $this->addToAssertionCount(1);
                }
            }
            try {
                BmltTabsTag::forList(self::ROOT, $ids, [], true);
                $this->fail('forList accepted ' . json_encode($ids));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        // Digit strings count; duplicates are written once.
        $this->assertSame('&meeting_ids%5B%5D=21480&meeting_ids%5B%5D=7', BmltTabsTag::customQuery(['21480', 7, 21480, 0]));
    }

    public function test_finder_uses_service_body_parent(): void
    {
        $tag = BmltTabsTag::forFinder(self::ROOT, [1155, 1163], [], false);

        $this->assertSame('[bmlt_tabs service_body_parent="1155,1163"]', $tag);
        $this->assertStringNotContainsString('custom_query', $tag);
        $this->assertDoesNotMatchRegularExpression('/\bservice_body="/', $tag);

        $this->expectException(\InvalidArgumentException::class);
        BmltTabsTag::forFinder(self::ROOT, [], [], false);
    }

    public function test_passthrough_sanitised(): void
    {
        $tag = BmltTabsTag::forList(self::ROOT, [21480], [
            'has_areas' => '1',
            'view_by' => 'city"] [bmlt_tabs service_body="1',
            'theme' => "  jack\n\tfrog  ",
            'Bad-Name' => '1',
            'onload=x' => '1',
            'root_server' => 'https://evil.example',
            'custom_query' => '&services[]=1',
            'service_body' => '9',
            'service_body_parent' => '9',
        ], false);

        $this->assertSame(
            [
                'custom_query' => '&meeting_ids%5B%5D=21480',
                'has_areas' => '1',
                'view_by' => 'city bmlt_tabs service_body=1',
                'theme' => 'jack frog',
            ],
            $this->attributes($tag)
        );
        $inner = $this->inner($tag);
        $this->assertStringNotContainsString(']', $inner);
        $this->assertStringNotContainsString('[', $inner);
        $this->assertStringNotContainsString('evil', $tag);
        // Every value is quoted: an even number of quotes, and nothing outside name="value" pairs.
        $this->assertSame(0, substr_count($inner, '"') % 2);
        $this->assertSame('bmlt_tabs', trim((string) preg_replace('/[a-z_]+="[^"]*"/', '', $inner)));
        $this->assertSame('', BmltTabsTag::cleanValue('"[]"'));
    }

    public function test_root_attr_when_differs(): void
    {
        $other = 'https://other.example/main_server';

        $this->assertSame(
            ['root_server' => $other, 'custom_query' => '&meeting_ids%5B%5D=1'],
            $this->attributes(BmltTabsTag::forList($other, [1], [], true))
        );
        $this->assertArrayNotHasKey('root_server', $this->attributes(BmltTabsTag::forList(self::ROOT, [1], [], false)));
        $this->assertSame(
            ['root_server' => $other, 'service_body_parent' => '1155'],
            $this->attributes(BmltTabsTag::forFinder($other, [1155], [], true))
        );
    }

    public function test_details_tag_has_no_attributes(): void
    {
        $this->assertSame('[bmlt_tabs]', BmltTabsTag::forDetails());
    }

    public function test_saved_finder_has_no_parent(): void
    {
        $this->assertSame('[bmlt_tabs]', BmltTabsTag::forSavedFinder([]));
        $this->assertSame('[bmlt_tabs view_by="city"]', BmltTabsTag::forSavedFinder(['view_by' => 'city', 'service_body_parent' => '9999']));
    }
}
