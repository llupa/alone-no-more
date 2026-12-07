<?php

declare(strict_types=1);

namespace App\Tests\World\Queue;

use App\World\Queue\QueueEvent;
use App\World\Queue\QueueEventRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Queue moments, as the server module writes them down.
 */
#[CoversClass(QueueEvent::class)]
#[CoversClass(QueueEventRepository::class)]
final class QueueEventTest extends TestCase
{
    public function testTheDungeonFinderDetailIsRead(): void
    {
        $event = new QueueEvent(1, 2503, 'Klemprime', 'lfg_queued', QueueEvent::parseDetail('dungeons=1,6,8;levels=15-25;members=2503:8,1286:4'));

        self::assertSame([1, 6, 8], $event->ints('dungeons'));
        self::assertSame([15, 25], $event->levels());
        self::assertSame([2503 => 8, 1286 => 4], $event->members());
    }

    public function testTheBattlegroundDetailIsRead(): void
    {
        $event = new QueueEvent(1, 2503, 'Klemprime', 'bg_queued', QueueEvent::parseDetail('bg=2;levels=10-19;min=5;max=10;party='));

        self::assertSame(2, $event->int('bg'));
        self::assertSame(10, $event->int('max'));
        self::assertSame([], $event->ints('party'));
    }

    /**
     * Zero is what the module writes when it found no level range at all.
     */
    public function testUnknownLevelsAreNull(): void
    {
        self::assertNull((new QueueEvent(1, 1, 'A', 'lfg_queued', QueueEvent::parseDetail('levels=0-0')))->levels());
        self::assertNull((new QueueEvent(1, 1, 'A', 'lfg_queued'))->levels());
    }

    /**
     * A worldserver still running the module from before queues were watched has no such
     * table. That has to read as "nothing yet", not an exception every second of the listener.
     */
    public function testAServerWithoutTheTableHasNothingToSay(): void
    {
        $characters = $this->createStub(Connection::class);
        $characters->method('fetchAllAssociative')->willThrowException($this->createStub(TableNotFoundException::class));
        $characters->method('fetchOne')->willThrowException($this->createStub(TableNotFoundException::class));

        $events = new QueueEventRepository($characters);

        self::assertSame([], $events->since(0));
        self::assertSame(0, $events->latestId());
    }

    public function testRowsBecomeEvents(): void
    {
        $characters = $this->createStub(Connection::class);
        $characters->method('fetchAllAssociative')->willReturn([
            ['id' => '7', 'player_guid' => '2503', 'player_name' => 'Klemprime', 'kind' => 'bg_queued', 'detail' => 'bg=2;max=10'],
        ]);

        $events = (new QueueEventRepository($characters))->since(0);

        self::assertCount(1, $events);
        self::assertSame(7, $events[0]->id);
        self::assertSame('bg_queued', $events[0]->kind);
        self::assertSame(['bg' => '2', 'max' => '10'], $events[0]->detail);
    }
}
