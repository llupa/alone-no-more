<?php

declare(strict_types=1);

namespace App\Herding;

use App\World\Model\CharacterClass;
use App\World\Model\CharacterRace;
use App\World\Model\Faction;
use App\World\Model\Position;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Recruits from the characters table, the same pool the herder stages the crowd from.
 */
#[AsAlias(RecruitPool::class)]
final readonly class RosterRecruits implements RecruitPool
{
    /** The open world: continents and the Ebon Hold. A bot in an instance is busy. */
    private const OPEN_WORLD_MAPS = [0, 1, 530, 571, 609];

    public function __construct(
        #[Target('characters')]
        private Connection $characters,
        private BotRoster $roster,
    ) {
    }

    public function onlineFree(
        Faction $faction,
        int $minLevel,
        int $maxLevel,
        array $classes,
        array $exclude,
        int $limit,
        ?Position $near = null,
    ): array {
        // Not grouped: a bot in someone's party has somewhere to be, and the dungeon finder
        // would sign the whole party up with it.
        // Alive, as of the last save: a dead bot never accepts an invitation.
        $sql = self::select(online: true, classes: $classes, exclude: $exclude)
            .' AND c.health > 0
               AND c.map IN (:maps)
               AND NOT EXISTS (SELECT 1 FROM group_member gm WHERE gm.memberGuid = c.guid)';

        $params = self::params($faction, $minLevel, $maxLevel, $classes, $exclude, $limit) + ['maps' => self::OPEN_WORLD_MAPS];
        $types = self::types($classes, $exclude) + ['maps' => ArrayParameterType::INTEGER];

        if (null !== $near) {
            // Same map first, then nearest: the people who would plausibly hear a call.
            $sql .= ' ORDER BY (c.map = :map) DESC, POW(c.position_x - :x, 2) + POW(c.position_y - :y, 2)';
            $params += ['map' => $near->mapId, 'x' => $near->x, 'y' => $near->y];
        } else {
            $sql .= ' ORDER BY RAND()';
        }

        return $this->fetch($sql.' LIMIT :limit', $params, $types);
    }

    public function dormant(Faction $faction, int $minLevel, int $maxLevel, array $classes, array $exclude, int $limit): array
    {
        // Initialised bots only (zone 0 never were): no gear, no talents, no sensible level.
        $sql = self::select(online: false, classes: $classes, exclude: $exclude).' AND c.zone <> 0 ORDER BY RAND() LIMIT :limit';

        return $this->fetch(
            $sql,
            self::params($faction, $minLevel, $maxLevel, $classes, $exclude, $limit),
            self::types($classes, $exclude),
        );
    }

    public function place(int $botGuid, Position $at, int $zoneId): bool
    {
        return $this->roster->placeDormant($botGuid, $at, $zoneId);
    }

    /**
     * @param CharacterClass[] $classes
     * @param int[]            $exclude
     */
    private static function select(bool $online, array $classes, array $exclude): string
    {
        return 'SELECT c.guid, c.name, c.level, c.class
                FROM characters c
                JOIN acore_auth.account a ON a.id = c.account
                WHERE a.username LIKE \'RNDBOT%\'
                  AND c.online = '.($online ? '1' : '0').'
                  AND c.level BETWEEN :min AND :max
                  AND c.race IN (:races)'
            .([] === $classes ? '' : ' AND c.class IN (:classes)')
            .([] === $exclude ? '' : ' AND c.guid NOT IN (:exclude)');
    }

    /**
     * @param CharacterClass[] $classes
     * @param int[]            $exclude
     *
     * @return array<string, mixed>
     */
    private static function params(Faction $faction, int $minLevel, int $maxLevel, array $classes, array $exclude, int $limit): array
    {
        $races = array_map(
            static fn (CharacterRace $r): int => $r->value,
            array_values(array_filter(CharacterRace::cases(), static fn (CharacterRace $r): bool => $r->faction() === $faction)),
        );

        return array_filter([
            'min' => max(1, $minLevel),
            'max' => $maxLevel,
            'races' => $races,
            'classes' => array_map(static fn (CharacterClass $c): int => $c->value, $classes),
            'exclude' => $exclude,
            'limit' => $limit,
        ], static fn (mixed $v): bool => [] !== $v);
    }

    /**
     * @param CharacterClass[] $classes
     * @param int[]            $exclude
     *
     * @return array<string, ArrayParameterType|ParameterType>
     */
    private static function types(array $classes, array $exclude): array
    {
        return array_filter([
            'races' => ArrayParameterType::INTEGER,
            'classes' => [] === $classes ? null : ArrayParameterType::INTEGER,
            'exclude' => [] === $exclude ? null : ArrayParameterType::INTEGER,
            'limit' => ParameterType::INTEGER,
        ], static fn (mixed $v): bool => null !== $v);
    }

    /**
     * @param array<string, mixed>                            $params
     * @param array<string, ArrayParameterType|ParameterType> $types
     *
     * @return Recruit[]
     */
    private function fetch(string $sql, array $params, array $types): array
    {
        return array_map(
            static fn (array $r): Recruit => new Recruit(
                guid: (int) $r['guid'],
                name: (string) $r['name'],
                level: (int) $r['level'],
                class: CharacterClass::tryFrom((int) $r['class']),
            ),
            $this->characters->fetchAllAssociative($sql, $params, $types),
        );
    }
}
