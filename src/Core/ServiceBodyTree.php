<?php

namespace NewMeetings\Core;

/**
 * The service body hierarchy from GetServiceBodies.
 *
 * GetChanges accepts one service_body_id and always includes child bodies, so the plugin queries the
 * "query body" of each configured body: its nearest ancestor-or-self of type RS, or the body itself when
 * there is none (spec §What counts as new). Step 3 then filters on the configured bodies, with their
 * children when recursive.
 *
 * A parent_id of "" or "0" means no parent (Delta S1: bmlt-server's source suggests "", live servers send "0").
 * Walks are guarded against cycles in bad data.
 */
class ServiceBodyTree
{
    /** @var array<int, array{parent: int, type: string, name: string}> */
    private array $bodies = [];

    /** @var array<int, int[]> */
    private array $children = [];

    /**
     * @param array<int, mixed> $rows GetServiceBodies rows.
     */
    public static function fromApi(array $rows): self
    {
        $tree = new self();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = self::id($row['id'] ?? null);
            if ($id === 0) {
                continue;
            }
            $tree->bodies[$id] = [
                'parent' => self::id($row['parent_id'] ?? null),
                'type' => strtoupper(trim(is_scalar($row['type'] ?? null) ? (string) $row['type'] : '')),
                'name' => is_scalar($row['name'] ?? null) ? (string) $row['name'] : '',
            ];
        }
        foreach ($tree->bodies as $id => $body) {
            if ($body['parent'] !== 0 && $body['parent'] !== $id) {
                $tree->children[$body['parent']][] = $id;
            }
        }
        foreach ($tree->children as &$list) {
            sort($list);
        }
        unset($list);

        return $tree;
    }

    public function has(int $id): bool
    {
        return isset($this->bodies[$id]);
    }

    /**
     * The parent ID, or 0 for a root body or an unknown one.
     */
    public function parentOf(int $id): int
    {
        return $this->bodies[$id]['parent'] ?? 0;
    }

    /**
     * The body's name, or '' when it is unknown.
     */
    public function name(int $id): string
    {
        return $this->bodies[$id]['name'] ?? '';
    }

    /**
     * The nearest ancestor-or-self of type RS; else $id itself (also for an unknown body).
     */
    public function queryBodyFor(int $id): int
    {
        $seen = [];
        $current = $id;
        while ($current !== 0 && isset($this->bodies[$current]) && !isset($seen[$current])) {
            if ($this->bodies[$current]['type'] === 'RS') {
                return $current;
            }
            $seen[$current] = true;
            $current = $this->bodies[$current]['parent'];
        }

        return $id;
    }

    /**
     * Distinct query bodies for several configured bodies, in the order first met (Delta N4).
     *
     * @param array<int, int> $ids
     *
     * @return int[]
     */
    public function queryBodiesFor(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$this->queryBodyFor((int) $id)] = true;
        }

        return array_keys($out);
    }

    /**
     * The bodies a meeting's current service_body_bigint may be in: $ids, plus all their descendants when
     * $recursive. Sorted ascending, no duplicates. Unknown IDs are kept as they are.
     *
     * @param array<int, int> $ids
     *
     * @return int[]
     */
    public function expand(array $ids, bool $recursive): array
    {
        $out = [];
        $queue = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !isset($out[$id])) {
                $out[$id] = true;
                $queue[] = $id;
            }
        }
        while ($recursive && $queue !== []) {
            $id = array_shift($queue);
            foreach ($this->children[$id] ?? [] as $child) {
                if (!isset($out[$child])) {
                    $out[$child] = true;
                    $queue[] = $child;
                }
            }
        }
        $list = array_keys($out);
        sort($list);

        return $list;
    }

    /**
     * @param mixed $value
     */
    private static function id($value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }
}
