<?php

declare(strict_types=1);

namespace App\World\Queue;

/**
 * The stream of queue moments the server module records, read like chat: a watermark and
 * everything after it.
 */
interface QueueEventsInterface
{
    /**
     * @return QueueEvent[]
     */
    public function since(int $watermark, int $limit = 20): array;

    /**
     * The newest id, for starting without replaying history.
     */
    public function latestId(): int;
}
