<?php

declare(strict_types=1);

namespace App\Tests\Director\Queue;

use App\Director\Queue\BattlegroundSides;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Both sides of a battleground filled, evenly matched but not to the head.
 */
#[CoversClass(BattlegroundSides::class)]
final class BattlegroundSidesTest extends TestCase
{
    /**
     * Across many draws: each side within a couple of the full size, never below what the
     * battleground needs to start, and the player's party always counted on their side.
     */
    public function testSidesStayNearFullAndNeverBelowTheMinimum(): void
    {
        $shortSides = 0;

        for ($seed = 1; $seed <= 200; ++$seed) {
            $sides = BattlegroundSides::plan(10, 5, 2, new Randomizer(new Mt19937($seed)));

            $ourSide = $sides['ours'] + 1 + 2;

            self::assertGreaterThanOrEqual(10 - BattlegroundSides::JITTER, $ourSide);
            self::assertLessThanOrEqual(10, $ourSide);
            self::assertGreaterThanOrEqual(10 - BattlegroundSides::JITTER, $sides['theirs']);
            self::assertLessThanOrEqual(10, $sides['theirs']);

            $shortSides += (int) ($ourSide < 10) + (int) ($sides['theirs'] < 10);
        }

        self::assertGreaterThan(0, $shortSides, 'some fights should not be exactly ten against ten');
    }

    public function testThePartyIsAlreadyOnOurSide(): void
    {
        $sides = BattlegroundSides::plan(10, 5, 4, new Randomizer(new Mt19937(7)));

        self::assertLessThanOrEqual(5, $sides['ours'], 'ten, less the player and four friends');
    }

    /**
     * Debug mode starts a battleground with one a side. The jitter must not take a side to zero.
     */
    public function testASmallBattlegroundStillHasSomebodyOnEachSide(): void
    {
        for ($seed = 1; $seed <= 50; ++$seed) {
            $sides = BattlegroundSides::plan(1, 1, 0, new Randomizer(new Mt19937($seed)));

            self::assertSame(['ours' => 0, 'theirs' => 1], $sides);
        }
    }
}
