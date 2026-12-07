<?php

declare(strict_types=1);

namespace App\Tests\Director\Queue;

use App\Herding\Recruit;
use App\Herding\RecruitPool;
use App\World\Model\CharacterClass;
use App\World\Model\Faction;
use App\World\Model\Position;

/**
 * A pool of bots, online and dormant, filtered the way the real pool filters the roster.
 */
final class StandingRecruits implements RecruitPool
{
    /** @var array<int, array{recruit: Recruit, faction: Faction, online: bool}> */
    private array $bots = [];

    /** @var array<int, Position> where dormant bots were put before logging in */
    public array $placed = [];

    public function add(int $guid, string $name, CharacterClass $class, Faction $faction = Faction::Alliance, int $level = 16, bool $online = true): self
    {
        $this->bots[$guid] = ['recruit' => new Recruit($guid, $name, $level, $class), 'faction' => $faction, 'online' => $online];

        return $this;
    }

    public function onlineFree(Faction $faction, int $minLevel, int $maxLevel, array $classes, array $exclude, int $limit, ?Position $near = null): array
    {
        return $this->pick(true, $faction, $minLevel, $maxLevel, $classes, $exclude, $limit);
    }

    public function dormant(Faction $faction, int $minLevel, int $maxLevel, array $classes, array $exclude, int $limit): array
    {
        return $this->pick(false, $faction, $minLevel, $maxLevel, $classes, $exclude, $limit);
    }

    public function place(int $botGuid, Position $at, int $zoneId): bool
    {
        $this->placed[$botGuid] = $at;

        return true;
    }

    /**
     * @param CharacterClass[] $classes
     * @param int[]            $exclude
     *
     * @return Recruit[]
     */
    private function pick(bool $online, Faction $faction, int $minLevel, int $maxLevel, array $classes, array $exclude, int $limit): array
    {
        $found = [];

        foreach ($this->bots as $guid => $bot) {
            if ($bot['online'] === $online
                && $bot['faction'] === $faction
                && $bot['recruit']->level >= $minLevel && $bot['recruit']->level <= $maxLevel
                && ([] === $classes || \in_array($bot['recruit']->class, $classes, true))
                && !\in_array($guid, $exclude, true)) {
                $found[] = $bot['recruit'];
            }
        }

        return \array_slice($found, 0, max(0, $limit));
    }
}
