<?php

declare(strict_types=1);

namespace App\Director\Queue;

use Random\Randomizer;

/**
 * How many bots each side of a battleground needs.
 *
 * Both sides filled to the battleground's size, near enough evenly matched but not to the head:
 * one side is sometimes a player or two short. A fight that is always exactly ten against ten
 * reads as arranged, and the real thing never was.
 */
final class BattlegroundSides
{
    /** The most one side may come up short. */
    public const JITTER = 2;

    /**
     * @param int $maxPerTeam the battleground's size, per side
     * @param int $minPerTeam the fewest it starts with, per side
     * @param int $party      how many queued with the player, not counting them
     *
     * @return array{ours: int, theirs: int} bots to bring, for the player's side and the other
     */
    public static function plan(int $maxPerTeam, int $minPerTeam, int $party, Randomizer $random): array
    {
        $max = max(1, $maxPerTeam);
        $min = min($max, max(1, $minPerTeam));

        $ourSide = $max;
        $theirSide = $max;

        $short = $random->getInt(0, self::JITTER);

        if ($short > 0) {
            if (0 === $random->getInt(0, 1)) {
                $ourSide -= $short;
            } else {
                $theirSide -= $short;
            }
        }

        // Never below what the battleground needs to start, and never fewer than are already
        // queued on our side: the player and their party are on it whatever we decide.
        $ourSide = min($max, max($ourSide, $min, 1 + $party));
        $theirSide = max($theirSide, $min);

        return ['ours' => max(0, $ourSide - 1 - $party), 'theirs' => $theirSide];
    }
}
