<?php

declare(strict_types=1);

namespace App\World\Queue;

/**
 * A moment in a player's wait for a dungeon or a battleground, as the server module saw it.
 *
 * The kinds:
 *  - `lfg_queued`: in the dungeon finder's queue, with what they asked for and who is with them
 *  - `lfg_dungeon`: the dungeon finder formed their group
 *  - `lfg_left`: out of the queue without a group
 *  - `bg_queued`: in a battleground's queue, with its bracket and team sizes
 *  - `bg_entered`, `bg_ended`: into the battleground, and out of it
 *  - `bg_left`: out of the queue without going in
 */
final readonly class QueueEvent
{
    /**
     * @param array<string, string> $detail what the module wrote, as key=value pairs
     */
    public function __construct(
        public int $id,
        public int $playerGuid,
        public string $playerName,
        public string $kind,
        public array $detail = [],
    ) {
    }

    /**
     * "key=value;key=value", the module's format, as a map.
     *
     * @return array<string, string>
     */
    public static function parseDetail(string $detail): array
    {
        $pairs = [];

        foreach (explode(';', $detail) as $pair) {
            if (str_contains($pair, '=')) {
                [$key, $value] = explode('=', $pair, 2);
                $pairs[trim($key)] = trim($value);
            }
        }

        return $pairs;
    }

    /**
     * A comma-separated list of numbers, such as dungeon ids or party guids.
     *
     * @return int[]
     */
    public function ints(string $key): array
    {
        $raw = $this->detail[$key] ?? '';

        return '' === $raw ? [] : array_values(array_filter(array_map(intval(...), explode(',', $raw))));
    }

    public function int(string $key, int $default = 0): int
    {
        return isset($this->detail[$key]) && is_numeric($this->detail[$key]) ? (int) $this->detail[$key] : $default;
    }

    /**
     * "15-25" as a pair, or null when the module could not say.
     *
     * @return array{int, int}|null
     */
    public function levels(): ?array
    {
        if (1 !== preg_match('/^(\d+)-(\d+)$/', $this->detail['levels'] ?? '', $m) || 0 === (int) $m[2]) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
    }

    /**
     * "2503:8,1286:4": each member with the dungeon finder roles held for them.
     *
     * @return array<int, int> guid => role flags
     */
    public function members(): array
    {
        $members = [];

        foreach (explode(',', $this->detail['members'] ?? '') as $member) {
            if (1 === preg_match('/^(\d+):(\d+)$/', trim($member), $m)) {
                $members[(int) $m[1]] = (int) $m[2];
            }
        }

        return $members;
    }
}
