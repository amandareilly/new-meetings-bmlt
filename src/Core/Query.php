<?php

namespace NewMeetings\Core;

use InvalidArgumentException;

/**
 * One list request: root server, service bodies, recursive, window days and dormancy months.
 *
 * The root is normalised (Delta C1) and the services are deduped and sorted, so equivalent requests share
 * one cache key. An empty root or service list is allowed here; the refresh rejects it before any call.
 */
class Query
{
    private string $root;

    /** @var int[] */
    private array $services;

    private bool $recursive;
    private int $days;
    private int $dormancyMonths;

    /**
     * @param array<int, int|string> $services
     *
     * @throws InvalidArgumentException When days or dormancy is below 1, or a service ID is not a positive integer.
     */
    public function __construct(string $root, array $services, bool $recursive, int $days, int $dormancyMonths)
    {
        if ($days < 1 || $dormancyMonths < 1) {
            throw new InvalidArgumentException('days and dormancy months must be at least 1.');
        }
        $ids = [];
        foreach ($services as $id) {
            if (is_string($id) && ctype_digit($id)) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('A service body ID must be a positive integer.');
            }
            $ids[$id] = true;
        }
        $ids = array_keys($ids);
        sort($ids);

        $this->root = Url::normaliseRoot(trim($root));
        $this->services = $ids;
        $this->recursive = $recursive;
        $this->days = $days;
        $this->dormancyMonths = $dormancyMonths;
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * @return int[] Sorted, no duplicates.
     */
    public function services(): array
    {
        return $this->services;
    }

    public function recursive(): bool
    {
        return $this->recursive;
    }

    public function days(): int
    {
        return $this->days;
    }

    public function dormancyMonths(): int
    {
        return $this->dormancyMonths;
    }

    /**
     * 16 hex characters identifying this request (list transients, last good lists, status).
     */
    public function key(): string
    {
        return substr(md5((string) json_encode($this->toArray())), 0, 16);
    }

    /**
     * 12 hex characters identifying the root server (failure flag, server info, bodies).
     */
    public function rootKey(): string
    {
        return substr(md5($this->root), 0, 12);
    }

    /**
     * @return array{root: string, services: int[], recursive: bool, days: int, dormancy: int}
     */
    public function toArray(): array
    {
        return [
            'root' => $this->root,
            'services' => $this->services,
            'recursive' => $this->recursive,
            'days' => $this->days,
            'dormancy' => $this->dormancyMonths,
        ];
    }
}
