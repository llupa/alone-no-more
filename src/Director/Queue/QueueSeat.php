<?php

declare(strict_types=1);

namespace App\Director\Queue;

/**
 * One bot signed up for someone's queue, and how far along it is.
 */
final readonly class QueueSeat
{
    /** Logging in; to be asked once it has arrived. */
    public const WAKING = 'waking';

    /** The order is with the server, which has not answered yet. */
    public const ASKED = 'asked';

    /** In the queue. */
    public const QUEUED = 'queued';

    /** Refused or never arrived. Kept so it is not asked again. */
    public const FAILED = 'failed';

    public function __construct(
        public int $id,
        public int $playerGuid,
        public string $kind,
        public string $slot,
        public int $botGuid,
        public int $classId,
        public string $state,
        public int $outboxId,
        public bool $woken,
        public int $since,
    ) {
    }

    /**
     * Whether this seat still counts towards its slot.
     */
    public function isTaken(): bool
    {
        return self::FAILED !== $this->state;
    }
}
