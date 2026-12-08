<?php

declare(strict_types=1);

namespace App\Tests\Director\Queue;

use App\Director\Queue\QueueFill;
use App\Director\Queue\QueueFiller;
use App\Director\Queue\QueueRequest;
use App\Tests\InMemoryState;
use App\Tests\Roleplay\ActorMother;
use App\World\Chat\BotSpeechDispatcher;
use App\World\GroupRepositoryInterface;
use App\World\Model\Actor;
use App\World\Model\CharacterClass;
use App\World\Model\Faction;
use App\World\Model\Position;
use App\World\WorldGatewayInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Random\Engine;
use Random\Randomizer;

/**
 * Filling the player's dungeon finder and battleground queues with bots.
 *
 * On a server of one, the dungeon finder never finds anyone and a battleground never starts:
 * mod-playerbots only queues the bots it manages itself, and the herder manages these. Driven
 * here the way the listener drives it: queue moments in, orders to the server module out, one
 * tick at a time, with the module's answers decided by each test.
 */
#[CoversClass(QueueFiller::class)]
#[CoversClass(QueueFill::class)]
final class QueueFillerTest extends TestCase
{
    private const PLAYER = 2503;
    private const NOW = 1_000_000;

    private ScriptedQueueEvents $events;
    private AnsweringOutbox $outbox;
    private StandingRecruits $pool;
    private QueueFill $fill;

    /** @var array<int, Actor> who the world says is online */
    private array $online = [];

    /** @var int[] the player's party, as the group tables have it */
    private array $party = [];

    protected function setUp(): void
    {
        $this->events = new ScriptedQueueEvents();
        $this->outbox = new AnsweringOutbox();
        $this->pool = new StandingRecruits();
        $this->fill = new QueueFill(InMemoryState::create());
        $this->online = [self::PLAYER => ActorMother::player(self::PLAYER, 'Klemprime', level: 16, at: new Position(-9464.0, 62.0, 56.0, 0), zoneId: 12)];
    }

    /**
     * Alone and queued as damage, the player needs a tank, a healer and two more damage dealers,
     * each signed up for the same dungeons so the dungeon finder puts them together.
     */
    public function testASoloPlayerIsJoinedByATankAHealerAndTwoDamageDealers(): void
    {
        $this->pool
            ->add(1, 'Tankard', CharacterClass::Warrior)
            ->add(2, 'Mendwell', CharacterClass::Priest)
            ->add(3, 'Sparky', CharacterClass::Mage)
            ->add(4, 'Shiv', CharacterClass::Rogue)
            ->add(5, 'Arrow', CharacterClass::Hunter);

        [, $said] = $this->queueForDungeons();

        self::assertSame(['Klemprime is in the dungeon finder; finding a tank, a healer, 2 damage dealers'], $said);
        self::assertSame(
            [[1, 'tank;1,6,8'], [2, 'healer;1,6,8'], [3, 'damage;1,6,8'], [4, 'damage;1,6,8']],
            array_map(static fn (array $o): array => [$o['bot'], $o['message']], $this->outbox->of('lfg_join')),
        );
    }

    /**
     * The module refuses a bot that plays another role. The place goes to someone else, and the
     * one refused is never asked again.
     */
    public function testABotThatPlaysAnotherRoleIsReplacedAndNotAskedAgain(): void
    {
        $this->pool
            ->add(1, 'Tankard', CharacterClass::Warrior)
            ->add(6, 'Shieldwall', CharacterClass::Paladin);

        [$filler] = $this->queueForDungeons('2503:8,11:4,12:8,13:8');

        $this->outbox->answer('lfg_join', refuse: [1]);
        $filler->tick(self::NOW + 1);
        $filler->tick(self::NOW + 2);

        self::assertSame([1, 6], $this->outbox->botsSent('lfg_join'));
    }

    /**
     * Once the dungeon finder forms the group, the bots it took are in the player's party, where
     * the herder leaves them alone. The ones it did not take leave the queue.
     */
    public function testWhenTheGroupFormsTheBotsLeftOverLeaveTheQueue(): void
    {
        $this->pool
            ->add(1, 'Tankard', CharacterClass::Warrior)
            ->add(2, 'Mendwell', CharacterClass::Priest)
            ->add(3, 'Sparky', CharacterClass::Mage)
            ->add(4, 'Shiv', CharacterClass::Rogue);

        [$filler] = $this->queueForDungeons();
        $this->outbox->answer('lfg_join');
        $filler->tick(self::NOW + 1);

        $this->party = [1, 2, 3];
        $this->events->happen(self::PLAYER, 'lfg_dungeon');
        $said = $filler->tick(self::NOW + 2);

        self::assertSame([4], $this->outbox->botsSent('lfg_leave'));
        self::assertSame(['Klemprime has a dungeon group, 3 of them bots we found'], $said);
        self::assertNull($this->fill->request(self::PLAYER, QueueRequest::DUNGEON));
    }

    public function testLeavingTheQueueTakesEveryBotBackOut(): void
    {
        $this->pool
            ->add(1, 'Tankard', CharacterClass::Warrior)
            ->add(2, 'Mendwell', CharacterClass::Priest);

        [$filler] = $this->queueForDungeons('2503:8,11:8,12:8');
        $this->outbox->answer('lfg_join');

        $this->events->happen(self::PLAYER, 'lfg_left');
        $filler->tick(self::NOW + 1);

        self::assertSame([1, 2], $this->outbox->botsSent('lfg_leave'));
        self::assertSame([], $this->fill->protectedFor($this->online[self::PLAYER]));
    }

    /**
     * A bot logged out by the crowd sweep drops out of the queue with it, so queued bots are
     * spared, however far from the player they are standing.
     */
    public function testQueuedBotsAreSparedTheCrowdSweep(): void
    {
        $this->pool->add(1, 'Tankard', CharacterClass::Warrior);

        $this->queueForDungeons('2503:4,11:8,12:8,13:8');

        self::assertSame([1], $this->fill->protectedFor($this->online[self::PLAYER]));
    }

    /**
     * With nobody suitable out in the world, a dormant bot is placed beside the player, logged
     * in, and only asked once it has had time to arrive: an order sent to a character still
     * logging in is dropped.
     */
    public function testWithNobodyOnlineADormantBotIsWokenBesideThePlayerAndAskedOnceItArrives(): void
    {
        $this->pool->add(7, 'Sleepyhead', CharacterClass::Priest, online: false);

        [$filler] = $this->queueForDungeons('2503:2,11:8,12:8,13:8');

        self::assertSame([7], $this->outbox->botsSent('login'));
        self::assertTrue($this->online[self::PLAYER]->position->equals($this->pool->placed[7]));
        self::assertSame([], $this->outbox->of('lfg_join'), 'not asked while still logging in');

        $this->online[7] = ActorMother::bot(7, 'Sleepyhead', level: 16);
        $filler->tick(self::NOW + 10);

        self::assertSame([[7, 'healer;1,6,8']], array_map(static fn (array $o): array => [$o['bot'], $o['message']], $this->outbox->of('lfg_join')));
    }

    /**
     * A bot we woke only to sign it up goes back to sleep if it is turned away.
     */
    public function testABotWokenForTheQueueAndTurnedAwayIsLoggedOutAgain(): void
    {
        $this->pool->add(7, 'Sleepyhead', CharacterClass::Priest, online: false);

        [$filler] = $this->queueForDungeons('2503:2,11:8,12:8,13:8');
        $this->online[7] = ActorMother::bot(7, 'Sleepyhead', level: 16);
        $filler->tick(self::NOW + 10);

        $this->outbox->answer('lfg_join', refuse: [7]);
        $filler->tick(self::NOW + 11);

        self::assertSame([7], $this->outbox->botsSent('logout'));
    }

    public function testAFullPartyIsLeftToQueueOnItsOwn(): void
    {
        $this->pool->add(1, 'Tankard', CharacterClass::Warrior);

        [$filler, $said] = $this->queueForDungeons('2503:8,11:2,12:4,13:8,14:8');

        self::assertSame([], $said);
        self::assertSame([], $filler->tick(self::NOW + 1));
        self::assertSame([], $this->outbox->orders);
    }

    /**
     * A queue that never pops is let go, and its bots go back to the world.
     */
    public function testAQueueThatNeverPopsIsGivenUp(): void
    {
        $this->pool->add(1, 'Tankard', CharacterClass::Warrior);

        [$filler] = $this->queueForDungeons('2503:4,11:8,12:8,13:8');
        $said = $filler->tick(self::NOW + 45 * 60 + 1);

        self::assertSame([1], $this->outbox->botsSent('lfg_leave'));
        self::assertSame(['Nobody came for the queue in time; 1 bots back to the world'], $said);
    }

    /**
     * Both sides, from the player's bracket: the player's side from their faction, the other
     * side from the other one, each with a couple of healers among them.
     *
     * The other side is only ever woken, in its own capital. Bots of the other faction already
     * online are out in the world, and for them that is usually the player's territory: woken
     * where the crowd had left them, Horde recruits died to the guards in Darnassus over and
     * over, and a dead bot never accepts an invitation, so the match never filled.
     */
    public function testBothSidesOfABattlegroundAreFilledFromTheBracket(): void
    {
        foreach ([CharacterClass::Priest, CharacterClass::Shaman, CharacterClass::Paladin] as $i => $class) {
            $this->pool->add(100 + $i, 'Healer'.$i, $class, level: 15);
            $this->pool->add(200 + $i, 'Heiler'.$i, $class, Faction::Horde, level: 15, online: false);
        }

        for ($i = 3; $i < 15; ++$i) {
            $this->pool->add(100 + $i, 'Ally'.$i, CharacterClass::Mage, level: 12);
            $this->pool->add(200 + $i, 'Horde'.$i, CharacterClass::Warlock, Faction::Horde, level: 18, online: false);
        }

        $this->pool->add(300, 'TooOld', CharacterClass::Mage, level: 25);
        $this->pool->add(400, 'Wanderer', CharacterClass::Rogue, Faction::Horde, level: 15);

        $filler = $this->filler();
        $filler->tick(self::NOW);
        $this->events->happen(self::PLAYER, 'bg_queued', 'bg=2;levels=10-19;min=5;max=10;party=');
        $said = $filler->tick(self::NOW);

        $woken = $this->outbox->botsSent('login');
        self::assertCount(10, $woken);
        self::assertNotContains(400, $woken, 'the other side is never taken from the world');

        foreach ($woken as $guid) {
            self::assertSame(1, $this->pool->placed[$guid]->mapId, 'woken in Orgrimmar');
            $this->online[$guid] = ActorMother::bot($guid, 'Horde', level: 15);
        }

        $filler->tick(self::NOW + 10);

        $joins = $this->outbox->of('bg_join');
        $ours = array_values(array_filter(array_column($joins, 'bot'), static fn (int $g): bool => $g < 200));
        $theirs = array_values(array_filter(array_column($joins, 'bot'), static fn (int $g): bool => $g >= 200 && $g < 300));

        self::assertSame(['Klemprime is queued for a battleground; bringing 9 for their side and 10 for the other'], $said);
        self::assertCount(9, $ours);
        self::assertCount(10, $theirs);
        self::assertNotContains(300, array_column($joins, 'bot'), 'outside the bracket');
        self::assertSame(['2'], array_values(array_unique(array_column($joins, 'message'))));
        self::assertGreaterThanOrEqual(2, \count(array_intersect($ours, [100, 101, 102])), 'healers on our side');
        self::assertGreaterThanOrEqual(2, \count(array_intersect($theirs, [200, 201, 202])), 'healers on theirs');
    }

    /**
     * The other side is nowhere near the player by definition, so the crowd sweep would send it
     * home on its next pass if nothing spoke for it.
     */
    public function testTheOtherSideIsSparedTheCrowdSweepUntilTheBattlegroundIsOver(): void
    {
        $this->pool->add(201, 'Grunt', CharacterClass::Warrior, Faction::Horde, level: 15, online: false);

        $filler = $this->filler();
        $filler->tick(self::NOW);
        $this->events->happen(self::PLAYER, 'bg_queued', 'bg=2;levels=10-19;min=5;max=10;party=');
        $filler->tick(self::NOW);
        $this->online[201] = ActorMother::bot(201, 'Grunt', level: 15);
        $filler->tick(self::NOW + 10);
        $this->outbox->answer('bg_join');

        self::assertSame([201], $this->fill->protectedFor($this->online[self::PLAYER]));

        $this->events->happen(self::PLAYER, 'bg_entered');
        $this->events->happen(self::PLAYER, 'bg_ended');
        $said = $filler->tick(self::NOW + 600);

        self::assertSame([[201, '2']], array_map(static fn (array $o): array => [$o['bot'], $o['message']], $this->outbox->of('bg_leave')));
        self::assertSame([], $this->fill->protectedFor($this->online[self::PLAYER]));
        self::assertSame(['Klemprime went into the battleground', 'Klemprime is out of the battleground; 1 bots back to the world'], $said);
    }

    /**
     * A recruit still outside two minutes after the player went in is lost: dead somewhere, or
     * its invitation lapsed. It leaves the queue and someone else is asked.
     */
    public function testARecruitStillOutsideAfterTheMatchStartedIsReplaced(): void
    {
        $this->pool
            ->add(101, 'Outside', CharacterClass::Mage, level: 15)
            ->add(102, 'Inside', CharacterClass::Mage, level: 15)
            ->add(103, 'Spare', CharacterClass::Mage, level: 15);

        $filler = $this->filler();
        $filler->tick(self::NOW);
        $this->events->happen(self::PLAYER, 'bg_queued', 'bg=2;levels=10-19;min=1;max=3;party=');
        $filler->tick(self::NOW);
        $this->outbox->answer('bg_join');
        $filler->tick(self::NOW + 1);

        // In Warsong Gulch with one of the two; the other is still standing in Darnassus.
        $warsong = new Position(1520.0, 1480.0, 352.0, 489);
        $this->online[self::PLAYER] = ActorMother::player(self::PLAYER, 'Klemprime', level: 16, at: $warsong, zoneId: 3277);
        $this->online[102] = ActorMother::bot(102, 'Inside', level: 15, at: $warsong);
        $this->online[101] = ActorMother::bot(101, 'Outside', level: 15, at: new Position(9947.0, 2482.0, 1316.0, 1));

        $filler->tick(self::NOW + 2);    // notices they are in
        $filler->tick(self::NOW + 100);  // too soon to give up on anyone

        self::assertNotContains(103, $this->outbox->botsSent('bg_join'));

        $filler->tick(self::NOW + 130);

        self::assertContains(103, $this->outbox->botsSent('bg_join'), 'someone else is asked');
        self::assertSame(1, \count(array_filter($this->fill->seats(self::PLAYER, QueueRequest::BATTLEGROUND), static fn ($s): bool => !$s->isTaken())), 'the one outside is given up on');
    }

    /**
     * AzerothCore only re-reads a battleground queue when something happens in it, so a match
     * that started at five a side stayed at five a side with ten more bots waiting. A waiting
     * recruit leaving and rejoining is enough to make it fill every free place.
     */
    public function testTheQueueIsNudgedWhileRecruitsWaitOutside(): void
    {
        $this->pool
            ->add(101, 'Waiting', CharacterClass::Mage, level: 15)
            ->add(102, 'Inside', CharacterClass::Mage, level: 15);

        $filler = $this->filler();
        $filler->tick(self::NOW);
        $this->events->happen(self::PLAYER, 'bg_queued', 'bg=2;levels=10-19;min=1;max=3;party=');
        $filler->tick(self::NOW);
        $this->outbox->answer('bg_join');
        $filler->tick(self::NOW + 1);

        $warsong = new Position(1520.0, 1480.0, 352.0, 489);
        $this->online[self::PLAYER] = ActorMother::player(self::PLAYER, 'Klemprime', level: 16, at: $warsong, zoneId: 3277);
        $this->online[102] = ActorMother::bot(102, 'Inside', level: 15, at: $warsong);
        $this->online[101] = ActorMother::bot(101, 'Waiting', level: 15, at: new Position(-8865.0, 671.0, 98.0, 0));

        $filler->tick(self::NOW + 2);   // notices they are in
        $filler->tick(self::NOW + 3);   // and nudges at once
        $filler->tick(self::NOW + 10);  // but not again so soon

        self::assertSame([101], $this->outbox->botsSent('bg_leave'));
        self::assertSame([101, 102, 101], $this->outbox->botsSent('bg_join'), 'left and joined again, once');

        $filler->tick(self::NOW + 30);

        self::assertCount(2, $this->outbox->of('bg_leave'), 'nudged again while still waiting');
    }

    /**
     * At the end of a match the bots are saved back home before the player is, so for a moment
     * everyone looks outside. That is the match being over, not everyone being lost.
     */
    public function testNobodyIsPulledWhenTheWholeSideIsBackOutside(): void
    {
        $this->pool
            ->add(101, 'First', CharacterClass::Mage, level: 15)
            ->add(102, 'Second', CharacterClass::Mage, level: 15);

        $filler = $this->filler();
        $filler->tick(self::NOW);
        $this->events->happen(self::PLAYER, 'bg_queued', 'bg=2;levels=10-19;min=1;max=3;party=');
        $filler->tick(self::NOW);
        $this->outbox->answer('bg_join');
        $filler->tick(self::NOW + 1);

        $this->online[self::PLAYER] = ActorMother::player(self::PLAYER, 'Klemprime', level: 16, at: new Position(1520.0, 1480.0, 352.0, 489), zoneId: 3277);
        $this->online[101] = ActorMother::bot(101, 'First', level: 15, at: new Position(9947.0, 2482.0, 1316.0, 1));
        $this->online[102] = ActorMother::bot(102, 'Second', level: 15, at: new Position(9950.0, 2480.0, 1316.0, 1));

        $filler->tick(self::NOW + 2);
        $filler->tick(self::NOW + 300);

        self::assertSame([], $this->outbox->of('bg_leave'));
    }

    /**
     * The match is over once the player is back out in the world, whether or not the server
     * module saw them leave. It did not, the first time: it lost them on the loading screen.
     */
    public function testBackInTheWorldAfterTheMatchReleasesEveryone(): void
    {
        $this->pool->add(101, 'Recruit', CharacterClass::Mage, level: 15);

        $filler = $this->filler();
        $filler->tick(self::NOW);
        $this->events->happen(self::PLAYER, 'bg_queued', 'bg=2;levels=10-19;min=1;max=2;party=');
        $filler->tick(self::NOW);
        $this->outbox->answer('bg_join');
        $filler->tick(self::NOW + 1);

        $stormwind = $this->online[self::PLAYER];
        $this->online[self::PLAYER] = ActorMother::player(self::PLAYER, 'Klemprime', level: 16, at: new Position(1520.0, 1480.0, 352.0, 489), zoneId: 3277);
        $filler->tick(self::NOW + 2);

        $this->online[self::PLAYER] = $stormwind;
        $said = $filler->tick(self::NOW + 600);

        self::assertSame(['Klemprime is out of the battleground; 1 bots back to the world'], $said);
        self::assertSame([101], $this->outbox->botsSent('bg_leave'));
        self::assertNull($this->fill->request(self::PLAYER, QueueRequest::BATTLEGROUND));
    }

    /**
     * Queues the player joined before the listener started are not ours to fill.
     */
    public function testQueuesFromBeforeTheListenerStartedAreLeftAlone(): void
    {
        $this->pool->add(1, 'Tankard', CharacterClass::Warrior);
        $this->events->happen(self::PLAYER, 'lfg_queued', 'dungeons=1;levels=15-25;members=2503:8');

        self::assertSame([], $this->filler()->tick(self::NOW));
        self::assertSame([], $this->outbox->orders);
    }

    /**
     * The player joins the dungeon finder for Wailing Caverns, the Deadmines or Shadowfang Keep.
     *
     * @param string $roles members as the dungeon finder holds them, guid:role flags
     *
     * @return array{QueueFiller, string[]} the filler, and what it said about it
     */
    private function queueForDungeons(string $roles = '2503:8'): array
    {
        $filler = $this->filler();
        $filler->tick(self::NOW);

        $this->events->happen(self::PLAYER, 'lfg_queued', 'dungeons=1,6,8;levels=15-25;members='.$roles);

        return [$filler, $filler->tick(self::NOW)];
    }

    private function filler(): QueueFiller
    {
        $world = $this->createStub(WorldGatewayInterface::class);
        $world->method('findActorByGuid')->willReturnCallback(fn (int $guid): ?Actor => $this->online[$guid] ?? null);

        $groups = $this->createStub(GroupRepositoryInterface::class);
        $groups->method('memberGuidsWith')->willReturnCallback(fn (): array => $this->party);

        return new QueueFiller(
            $this->events,
            $this->fill,
            $this->pool,
            new BotSpeechDispatcher($this->outbox),
            $world,
            $groups,
            // Never short: both sides at full size, so the counts can be stated exactly.
            new Randomizer(new class implements Engine {
                public function generate(): string
                {
                    return "\0\0\0\0\0\0\0\0";
                }
            }),
        );
    }
}
