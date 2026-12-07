<?php

declare(strict_types=1);

namespace App\Director\Queue;

use App\Config\StateDatabase;
use App\Herding\ProtectedBots;
use App\World\Model\Actor;
use Doctrine\DBAL\Connection;

/**
 * Who is waiting for a queue, and which bots were signed up for them.
 *
 * Written down, not held in memory: a listener restarted mid-queue must still know which bots
 * to take back out, or they wait in the dungeon finder for a group that never comes.
 *
 * Also the herder's reason to leave those bots alone. A bot logged out by the crowd sweep drops
 * out of the queue with it, and the other side of a battleground is nowhere near the player by
 * definition, so without this the herder would send the whole enemy team home on its next pass.
 */
final class QueueFill implements ProtectedBots
{
    public function __construct(
        private readonly StateDatabase $state,
    ) {
    }

    /**
     * Start a request, replacing any earlier one of the same kind along with its seats.
     *
     * @param array<string, mixed> $detail
     * @param array<string, int>   $wanted
     */
    public function open(int $playerGuid, string $kind, array $detail, array $wanted, int $now): void
    {
        $this->close($playerGuid, $kind);

        $this->connection()->insert('queue_request', [
            'player_guid' => $playerGuid,
            'kind' => $kind,
            'detail' => json_encode($detail, \JSON_THROW_ON_ERROR),
            'wanted' => json_encode($wanted, \JSON_THROW_ON_ERROR),
            'opened_at' => $now,
        ]);
    }

    /**
     * Note when the player went into the battleground or dungeon the request was for.
     */
    public function markEntered(QueueRequest $request, int $now): void
    {
        $this->connection()->update(
            'queue_request',
            ['detail' => json_encode(['entered' => $now] + $request->detail, \JSON_THROW_ON_ERROR)],
            ['player_guid' => $request->playerGuid, 'kind' => $request->kind],
        );
    }

    public function request(int $playerGuid, string $kind): ?QueueRequest
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT * FROM queue_request WHERE player_guid = :player AND kind = :kind',
            ['player' => $playerGuid, 'kind' => $kind],
        );

        return false === $row ? null : self::toRequest($row);
    }

    /**
     * @return QueueRequest[]
     */
    public function requests(): array
    {
        return array_map(
            self::toRequest(...),
            $this->connection()->fetchAllAssociative('SELECT * FROM queue_request ORDER BY opened_at'),
        );
    }

    /**
     * Forget a request and every seat taken for it.
     */
    public function close(int $playerGuid, string $kind): void
    {
        $params = ['player' => $playerGuid, 'kind' => $kind];

        $this->connection()->executeStatement('DELETE FROM queue_seat WHERE player_guid = :player AND kind = :kind', $params);
        $this->connection()->executeStatement('DELETE FROM queue_request WHERE player_guid = :player AND kind = :kind', $params);
    }

    /**
     * @return QueueSeat[]
     */
    public function seats(int $playerGuid, string $kind): array
    {
        return array_map(
            self::toSeat(...),
            $this->connection()->fetchAllAssociative(
                'SELECT * FROM queue_seat WHERE player_guid = :player AND kind = :kind ORDER BY id',
                ['player' => $playerGuid, 'kind' => $kind],
            ),
        );
    }

    public function seat(
        int $playerGuid,
        string $kind,
        string $slot,
        int $botGuid,
        int $classId,
        string $state,
        int $outboxId,
        bool $woken,
        int $now,
    ): void {
        $this->connection()->insert('queue_seat', [
            'player_guid' => $playerGuid,
            'kind' => $kind,
            'slot' => $slot,
            'bot_guid' => $botGuid,
            'class_id' => $classId,
            'state' => $state,
            'outbox_id' => $outboxId,
            'woken' => $woken ? 1 : 0,
            'since' => $now,
        ]);
    }

    public function mark(int $seatId, string $state, ?int $outboxId = null, ?int $now = null): void
    {
        $values = ['state' => $state];

        if (null !== $outboxId) {
            $values['outbox_id'] = $outboxId;
        }

        if (null !== $now) {
            $values['since'] = $now;
        }

        $this->connection()->update('queue_seat', $values, ['id' => $seatId]);
    }

    /**
     * Every bot that has a seat anywhere, refused ones included: none of them is offered again.
     *
     * @return int[]
     */
    public function botsWithSeats(): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT DISTINCT bot_guid FROM queue_seat'));
    }

    /**
     * Every bot still waiting or playing on someone's behalf. Not only this player's: the sweep
     * around one player must not log out the battleground another one is waiting for.
     *
     * @return int[]
     */
    public function protectedFor(Actor $player): array
    {
        return array_map(
            intval(...),
            $this->connection()->fetchFirstColumn('SELECT DISTINCT bot_guid FROM queue_seat WHERE state <> :failed', ['failed' => QueueSeat::FAILED]),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toRequest(array $row): QueueRequest
    {
        /** @var array<string, mixed> $detail */
        $detail = json_decode((string) $row['detail'], true, flags: \JSON_THROW_ON_ERROR);
        /** @var array<string, int> $wanted */
        $wanted = json_decode((string) $row['wanted'], true, flags: \JSON_THROW_ON_ERROR);

        return new QueueRequest((int) $row['player_guid'], (string) $row['kind'], $detail, $wanted, (int) $row['opened_at']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toSeat(array $row): QueueSeat
    {
        return new QueueSeat(
            id: (int) $row['id'],
            playerGuid: (int) $row['player_guid'],
            kind: (string) $row['kind'],
            slot: (string) $row['slot'],
            botGuid: (int) $row['bot_guid'],
            classId: (int) $row['class_id'],
            state: (string) $row['state'],
            outboxId: (int) $row['outbox_id'],
            woken: 1 === (int) $row['woken'],
            since: (int) $row['since'],
        );
    }

    private function connection(): Connection
    {
        return $this->state->connection();
    }
}
