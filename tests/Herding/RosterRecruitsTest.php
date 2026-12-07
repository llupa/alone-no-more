<?php

declare(strict_types=1);

namespace App\Tests\Herding;

use App\Herding\BotRoster;
use App\Herding\RosterRecruits;
use App\World\Model\CharacterClass;
use App\World\Model\CharacterRace;
use App\World\Model\Faction;
use App\World\Model\Position;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Finding bots to sign up for a queue, in the characters table.
 */
#[CoversClass(RosterRecruits::class)]
final class RosterRecruitsTest extends TestCase
{
    /** The last query the roster ran, and its parameters. */
    private string $sql = '';

    /** @var array<string, mixed> */
    private array $params = [];

    /**
     * Online, out in the world, ungrouped, of the right faction, level and class, nearest first.
     */
    public function testOnlineRecruitsAreFreeAndNearby(): void
    {
        $recruits = $this->recruits([['guid' => '1', 'name' => 'Tankard', 'level' => '16', 'class' => '1']]);

        $found = $recruits->onlineFree(Faction::Alliance, 14, 18, [CharacterClass::Warrior], [9], 1, new Position(-9464.0, 62.0, 56.0, 0));

        self::assertSame('Tankard', $found[0]->name);
        self::assertSame(CharacterClass::Warrior, $found[0]->class);

        self::assertStringContainsString('c.online = 1', $this->sql);
        self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM group_member', $this->sql, 'nobody already in a group');
        self::assertStringContainsString('ORDER BY (c.map = :map) DESC', $this->sql, 'nearest first');
        self::assertSame([0, 1, 530, 571, 609], $this->params['maps'], 'out in the world, not in an instance');
        self::assertSame([1], $this->params['classes']);
        self::assertSame([9], $this->params['exclude']);
        self::assertNotContains(CharacterRace::Orc->value, $this->params['races']);
        self::assertContains(CharacterRace::Human->value, $this->params['races']);
    }

    /**
     * Only bots that were ever initialised: zone 0 never was, and has no gear or talents.
     */
    public function testDormantRecruitsHaveBeenInTheWorldBefore(): void
    {
        $this->recruits([])->dormant(Faction::Horde, 10, 19, [], [], 5);

        self::assertStringContainsString('c.online = 0', $this->sql);
        self::assertStringContainsString('c.zone <> 0', $this->sql);
        self::assertStringNotContainsString(':classes', $this->sql, 'any class when none is named');
        self::assertContains(CharacterRace::Orc->value, $this->params['races']);
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function recruits(array $rows): RosterRecruits
    {
        $characters = $this->createStub(Connection::class);
        $characters->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql, array $params) use ($rows): array {
                $this->sql = $sql;
                $this->params = $params;

                return $rows;
            },
        );

        return new RosterRecruits($characters, new BotRoster($characters));
    }
}
