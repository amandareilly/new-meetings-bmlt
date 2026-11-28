<?php

namespace NewMeetings\Tests;

use InvalidArgumentException;
use NewMeetings\Core\Query;
use PHPUnit\Framework\TestCase;

class QueryTest extends TestCase
{
    public function test_equivalent_requests_share_a_key(): void
    {
        $a = new Query('https://bmlt.wszf.org/main_server/', [1163, 1155, 1163], true, 30, 12);
        $b = new Query('https://bmlt.wszf.org/main_server/index.php', ['1155', '1163'], true, 30, 12);

        $this->assertSame('https://bmlt.wszf.org/main_server', $a->root());
        $this->assertSame([1155, 1163], $a->services());
        $this->assertSame($a->key(), $b->key());
        $this->assertSame($a->rootKey(), $b->rootKey());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $a->key());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $a->rootKey());
        $this->assertSame(
            ['root' => 'https://bmlt.wszf.org/main_server', 'services' => [1155, 1163], 'recursive' => true, 'days' => 30, 'dormancy' => 12],
            $a->toArray()
        );
    }

    public function test_every_field_changes_the_key(): void
    {
        $base = new Query('https://bmlt.wszf.org/main_server', [1155], true, 30, 12);
        $variants = [
            new Query('https://other.example.org/main_server', [1155], true, 30, 12),
            new Query('https://bmlt.wszf.org/main_server', [1163], true, 30, 12),
            new Query('https://bmlt.wszf.org/main_server', [1155], false, 30, 12),
            new Query('https://bmlt.wszf.org/main_server', [1155], true, 45, 12),
            new Query('https://bmlt.wszf.org/main_server', [1155], true, 30, 6),
        ];
        $keys = array_map(static fn (Query $q): string => $q->key(), $variants);

        $this->assertNotContains($base->key(), $keys);
        $this->assertCount(5, array_unique($keys));
        $this->assertSame($base->rootKey(), $variants[1]->rootKey());
        $this->assertNotSame($base->rootKey(), $variants[0]->rootKey());
    }

    public function test_empty_root_and_services_allowed(): void
    {
        $q = new Query('', [], true, 30, 12);

        $this->assertSame('', $q->root());
        $this->assertSame([], $q->services());
    }

    /**
     * @return array<string, array{array<int, mixed>, int, int}>
     */
    public function invalidProvider(): array
    {
        return [
            'zero days' => [[1155], 0, 12],
            'zero dormancy' => [[1155], 30, 0],
            'zero id' => [[0], 30, 12],
            'negative id' => [[-5], 30, 12],
            'text id' => [['abc'], 30, 12],
        ];
    }

    /**
     * @dataProvider invalidProvider
     *
     * @param array<int, mixed> $services
     */
    public function test_invalid_values_rejected(array $services, int $days, int $dormancy): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Query('https://bmlt.wszf.org/main_server', $services, true, $days, $dormancy);
    }
}
