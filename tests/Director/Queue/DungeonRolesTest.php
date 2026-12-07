<?php

declare(strict_types=1);

namespace App\Tests\Director\Queue;

use App\Director\Queue\DungeonRoles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which places of a tank, a healer and three damage dealers a party leaves open.
 */
#[CoversClass(DungeonRoles::class)]
final class DungeonRolesTest extends TestCase
{
    private const T = DungeonRoles::TANK;
    private const H = DungeonRoles::HEALER;
    private const D = DungeonRoles::DAMAGE;

    /**
     * @param array<int, int>                            $members
     * @param array{tank: int, healer: int, damage: int} $open
     */
    #[DataProvider('parties')]
    public function testThePlacesLeftOpen(array $members, array $open): void
    {
        self::assertSame($open, DungeonRoles::missing($members));
    }

    /**
     * @return iterable<string, array{array<int, int>, array{tank: int, healer: int, damage: int}}>
     */
    public static function parties(): iterable
    {
        yield 'alone, as damage' => [[1 => self::D], ['tank' => 1, 'healer' => 1, 'damage' => 2]];
        yield 'alone, as a tank' => [[1 => self::T], ['tank' => 0, 'healer' => 1, 'damage' => 3]];

        // Bots are scarcest for tanking and healing, so someone willing to do anything is put
        // where a bot is easiest to find.
        yield 'alone, ticking everything' => [[1 => self::T | self::H | self::D], ['tank' => 1, 'healer' => 1, 'damage' => 2]];

        // The tank-only member is placed first, so the flexible one takes healer instead of
        // crowding them out of the one tank place.
        yield 'a tank, and someone who could tank or heal' => [[1 => self::T | self::H, 2 => self::T], ['tank' => 0, 'healer' => 0, 'damage' => 3]];

        yield 'nothing held for them counts as damage' => [[1 => 0], ['tank' => 1, 'healer' => 1, 'damage' => 2]];
        yield 'a full group' => [[1 => self::T, 2 => self::H, 3 => self::D, 4 => self::D, 5 => self::D], ['tank' => 0, 'healer' => 0, 'damage' => 0]];
        yield 'two tanks: the second has no place' => [[1 => self::T, 2 => self::T], ['tank' => 0, 'healer' => 1, 'damage' => 3]];
    }
}
