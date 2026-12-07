<?php

declare(strict_types=1);

namespace App\Herding;

use App\World\Model\CharacterClass;
use App\World\Model\Faction;
use App\World\Model\Position;

/**
 * Bots that could be signed up for a dungeon or a battleground on someone's behalf.
 *
 * Online ones first, out in the world: bringing in somebody who is already up and about is
 * free, and it is who would plausibly answer a call for a group. Dormant ones when there are not
 * enough.
 */
interface RecruitPool
{
    /**
     * Online bots in the open world with nobody to group with yet, nearest to $near first.
     *
     * @param CharacterClass[] $classes any of these, or any class when empty
     * @param int[]            $exclude guids not to offer, such as those tried already
     *
     * @return Recruit[]
     */
    public function onlineFree(
        Faction $faction,
        int $minLevel,
        int $maxLevel,
        array $classes,
        array $exclude,
        int $limit,
        ?Position $near = null,
    ): array;

    /**
     * Offline bots, ready to be logged in.
     *
     * @param CharacterClass[] $classes
     * @param int[]            $exclude
     *
     * @return Recruit[]
     */
    public function dormant(Faction $faction, int $minLevel, int $maxLevel, array $classes, array $exclude, int $limit): array;

    /**
     * Put an offline bot where it should appear when it logs in.
     *
     * @return bool false when it came online meanwhile and must be left where it is
     */
    public function place(int $botGuid, Position $at, int $zoneId): bool;
}
