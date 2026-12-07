<?php

declare(strict_types=1);

namespace App\World\Queue;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Queue moments, as mod-anm-bridge recorded them in `anm_queue_event`.
 *
 * The module creates that table when the worldserver starts. A server still running an older
 * build of the module has no such table, and that has to mean "nothing to fill" rather than an
 * exception every second in the listener's loop.
 */
#[AsAlias(QueueEventsInterface::class)]
final readonly class QueueEventRepository implements QueueEventsInterface
{
    public function __construct(
        #[Target('characters')]
        private Connection $characters,
    ) {
    }

    public function since(int $watermark, int $limit = 20): array
    {
        try {
            $rows = $this->characters->fetchAllAssociative(
                'SELECT id, player_guid, player_name, kind, detail
                 FROM anm_queue_event WHERE id > :since ORDER BY id LIMIT :limit',
                ['since' => $watermark, 'limit' => $limit],
                ['since' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
            );
        } catch (TableNotFoundException) {
            return [];
        }

        return array_map(static fn (array $r): QueueEvent => new QueueEvent(
            id: (int) $r['id'],
            playerGuid: (int) $r['player_guid'],
            playerName: (string) $r['player_name'],
            kind: (string) $r['kind'],
            detail: QueueEvent::parseDetail((string) $r['detail']),
        ), $rows);
    }

    public function latestId(): int
    {
        try {
            $id = $this->characters->fetchOne('SELECT MAX(id) FROM anm_queue_event');
        } catch (TableNotFoundException) {
            return 0;
        }

        return false === $id || null === $id ? 0 : (int) $id;
    }
}
