<?php

declare(strict_types=1);

namespace App\Tests\Director\Queue;

use App\World\Queue\QueueEvent;
use App\World\Queue\QueueEventsInterface;

/**
 * Queue moments as a test says they happened, read the way the listener reads the real ones.
 */
final class ScriptedQueueEvents implements QueueEventsInterface
{
    /** @var QueueEvent[] */
    private array $events = [];

    private int $nextId = 1;

    public function happen(int $playerGuid, string $kind, string $detail = '', string $playerName = 'Klemprime'): void
    {
        $this->events[] = new QueueEvent($this->nextId++, $playerGuid, $playerName, $kind, QueueEvent::parseDetail($detail));
    }

    public function since(int $watermark, int $limit = 20): array
    {
        return \array_slice(array_values(array_filter($this->events, static fn (QueueEvent $e): bool => $e->id > $watermark)), 0, $limit);
    }

    public function latestId(): int
    {
        return $this->nextId - 1;
    }
}
