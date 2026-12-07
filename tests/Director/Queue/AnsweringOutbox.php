<?php

declare(strict_types=1);

namespace App\Tests\Director\Queue;

use App\World\OutboxInterface;

/**
 * The server module's outbox, with the server's answers decided by the test.
 *
 * Orders stay pending until the test answers them, the way the module answers on its next tick.
 */
final class AnsweringOutbox implements OutboxInterface
{
    /** @var array<int, array{bot: int, action: string, message: string, status: string}> */
    public array $orders = [];

    private int $nextId = 1;

    public function queue(int $botGuid, string $action, string $message, int $targetGuid = 0): int
    {
        $id = $this->nextId++;
        $this->orders[$id] = ['bot' => $botGuid, 'action' => $action, 'message' => $message, 'status' => 'pending'];

        return $id;
    }

    /**
     * Answer every pending order of one kind: done, or refused unless the bot is in $refuse.
     *
     * @param int[] $refuse bots the server turns away
     */
    public function answer(string $action, array $refuse = []): void
    {
        foreach ($this->orders as $id => $order) {
            if ($action === $order['action'] && 'pending' === $order['status']) {
                $this->orders[$id]['status'] = \in_array($order['bot'], $refuse, true) ? 'failed' : 'done';
            }
        }
    }

    /**
     * @return array<int, array{bot: int, action: string, message: string, status: string}>
     */
    public function of(string $action): array
    {
        return array_values(array_filter($this->orders, static fn (array $o): bool => $action === $o['action']));
    }

    /**
     * @return int[]
     */
    public function botsSent(string $action): array
    {
        return array_column($this->of($action), 'bot');
    }

    public function awaitOutcome(int $outboxId, float $seconds = 2.0): array
    {
        $status = $this->orders[$outboxId]['status'] ?? 'pending';

        return ['done' => 'done' === $status, 'error' => ''];
    }

    public function latest(int $botGuid, string $action): ?array
    {
        return null;
    }

    public function statusOf(int $outboxId): ?string
    {
        return $this->orders[$outboxId]['status'] ?? null;
    }
}
