<?php

declare(strict_types=1);

namespace App\Director\Queue;

/**
 * Which places in a five-person dungeon group the party leaves open.
 *
 * A group is a tank, a healer and three damage. Each member comes with the roles the dungeon
 * finder holds for them, as role flags, and may have ticked several.
 */
final class DungeonRoles
{
    public const TANK = 0x02;
    public const HEALER = 0x04;
    public const DAMAGE = 0x08;

    /** The shape of a group. */
    private const SLOTS = ['tank' => 1, 'healer' => 1, 'damage' => 3];

    /**
     * Someone who ticked several roles is placed in damage first, then healer, then tank.
     * Tanks and healers are the places bots are scarcest for, so a player willing to do anything
     * is better used where a bot is easiest to find.
     */
    private const PREFERENCE = ['damage' => self::DAMAGE, 'healer' => self::HEALER, 'tank' => self::TANK];

    /**
     * @param array<int, int> $members guid => role flags, everyone already in the queue together
     *
     * @return array{tank: int, healer: int, damage: int} places to fill
     */
    public static function missing(array $members): array
    {
        $open = self::SLOTS;

        // The least flexible first, so someone who can only tank is not crowded out of the one
        // tank place by someone who could have done anything.
        $flags = array_values($members);
        usort($flags, static fn (int $a, int $b): int => self::count($a) <=> self::count($b));

        foreach ($flags as $roles) {
            // Nothing held for them is taken as damage: it is where they do least harm.
            $roles = 0 === ($roles & (self::TANK | self::HEALER | self::DAMAGE)) ? self::DAMAGE : $roles;

            foreach (self::PREFERENCE as $slot => $flag) {
                if (0 !== ($roles & $flag) && $open[$slot] > 0) {
                    --$open[$slot];

                    break;
                }
            }
        }

        return $open;
    }

    private static function count(int $roles): int
    {
        return (int) (0 !== ($roles & self::TANK)) + (int) (0 !== ($roles & self::HEALER)) + (int) (0 !== ($roles & self::DAMAGE));
    }
}
