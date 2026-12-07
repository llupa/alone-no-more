<?php

declare(strict_types=1);

namespace App\Director\Queue;

/**
 * A player waiting for a dungeon or a battleground, as written down.
 */
final readonly class QueueRequest
{
    public const DUNGEON = 'dungeon';
    public const BATTLEGROUND = 'battleground';

    /**
     * @param array<string, mixed> $detail what was asked for: dungeons or bg, faction, level range
     * @param array<string, int>   $wanted slot => how many bots it needs
     */
    public function __construct(
        public int $playerGuid,
        public string $kind,
        public array $detail,
        public array $wanted,
        public int $openedAt,
    ) {
    }

    public function minLevel(): int
    {
        return (int) ($this->detail['min'] ?? 1);
    }

    public function maxLevel(): int
    {
        return (int) ($this->detail['max'] ?? 80);
    }

    /**
     * @return int[]
     */
    public function dungeons(): array
    {
        return array_map(intval(...), (array) ($this->detail['dungeons'] ?? []));
    }

    /**
     * When the player went in, or null while they are still waiting.
     */
    public function enteredAt(): ?int
    {
        return isset($this->detail['entered']) ? (int) $this->detail['entered'] : null;
    }

    public function battleground(): int
    {
        return (int) ($this->detail['bg'] ?? 0);
    }
}
