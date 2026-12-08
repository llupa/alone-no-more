<?php

declare(strict_types=1);

namespace App\Director\Queue;

use App\Herding\Recruit;
use App\Herding\RecruitPool;
use App\World\Chat\BotSpeechDispatcher;
use App\World\GroupRepositoryInterface;
use App\World\Model\Actor;
use App\World\Model\CharacterClass;
use App\World\Model\Faction;
use App\World\Model\Position;
use App\World\Queue\QueueEvent;
use App\World\Queue\QueueEventsInterface;
use App\World\WorldGatewayInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Random\Randomizer;

/**
 * Fills the player's dungeon finder and battleground queues with bots.
 *
 * On a server of one, the dungeon finder never finds anyone and a battleground never starts:
 * mod-playerbots only queues the bots it manages itself, and here the herder manages them. So
 * when the player queues, this signs up the people the queue is missing:
 *
 * - **Dungeon finder:** whatever the party leaves open of a tank, a healer and three damage,
 *   from the player's own faction, near their level, queued for the same dungeons so the dungeon
 *   finder puts them together.
 * - **Battlegrounds:** both sides, to the battleground's size, from its level bracket. The
 *   player's side from the player's faction and the other side from the other one, each with a
 *   healer or two, and one side sometimes a little short.
 *
 * Bots already out in the world come first, nearest the player; dormant ones are logged in when
 * there are not enough. The server module says which bots it took and which it turned away, and
 * the ones it turned away are replaced.
 *
 * Runs on the listener's loop, a little at a time: nothing here waits on the server.
 */
final class QueueFiller
{
    /** Long enough for a bot that was just logged in to be in the world. */
    private const WAKE_SECONDS = 10;

    /** A bot that has not arrived by now is not coming. */
    private const WAKE_GIVE_UP_SECONDS = 90;

    /** The module drains its outbox twice a second; an order unanswered this long is lost. */
    private const ANSWER_SECONDS = 15;

    /** Past this, the queue is not going to pop and the bots are better off back in the world. */
    private const GIVE_UP_SECONDS = 45 * 60;

    /**
     * How long after the player went in that a recruit still outside counts as lost. The queue
     * invites to free places within seconds; one that is still out by now is dead somewhere,
     * or its invitation lapsed.
     */
    private const STRAGGLER_SECONDS = 120;

    /**
     * How often to nudge a battleground's queue while recruits are still waiting outside.
     *
     * AzerothCore re-reads a battleground queue only when something happens in it: a join, a
     * leave, a player leaving the match. There is no periodic top-up for battlegrounds. The
     * recruits all join before the match exists, the match takes its minimum of five a side,
     * and nothing ever tells the queue to look again: everyone else waits forever. One waiting
     * recruit leaving and rejoining is such a happening, and the queue then fills every free
     * place in one go.
     */
    private const NUDGE_SECONDS = 20;

    /**
     * Where a dormant battleground recruit wakes: an inn in its own capital, out of reach of
     * the other side's guards. Woken where it was last saved, a Horde bot the crowd had left in
     * Darnassus died to the guards on arrival, again and again, and a dead bot never accepts an
     * invitation, so the match never filled.
     */
    private const ASSEMBLY = [
        'Alliance' => ['x' => -8865.0, 'y' => 671.0, 'z' => 98.0, 'map' => 0, 'zone' => 1519],  // Stormwind
        'Horde' => ['x' => 1632.0, 'y' => -4437.0, 'z' => 15.8, 'map' => 1, 'zone' => 1637],     // Orgrimmar
    ];

    /** How many refusals one request may collect before it stops asking. */
    private const MAX_REFUSALS = 25;

    /** How far from the player's level a dungeon companion may be. */
    private const LEVEL_TOLERANCE = 3;

    /** The share of each battleground side that should be able to heal. */
    private const HEALERS_PER_SIDE = 0.2;

    private const TANKS = [CharacterClass::Warrior, CharacterClass::Paladin, CharacterClass::DeathKnight, CharacterClass::Druid];
    private const HEALERS = [CharacterClass::Priest, CharacterClass::Shaman, CharacterClass::Paladin, CharacterClass::Druid];
    private const PURE_DAMAGE = [CharacterClass::Hunter, CharacterClass::Rogue, CharacterClass::Mage, CharacterClass::Warlock];

    private ?int $watermark = null;

    /** @var array<int, int> player guid => when their battleground's queue was last nudged */
    private array $nudged = [];

    public function __construct(
        private readonly QueueEventsInterface $events,
        private readonly QueueFill $fill,
        private readonly RecruitPool $pool,
        private readonly BotSpeechDispatcher $speech,
        private readonly WorldGatewayInterface $world,
        private readonly GroupRepositoryInterface $groups,
        private readonly Randomizer $random = new Randomizer(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Read what happened, then move every open request along.
     *
     * @return string[] what is worth saying in the listener's output
     */
    public function tick(?int $now = null): array
    {
        $now ??= time();
        $said = [];

        // Start from now, like the chat: a queue someone joined an hour ago, before the
        // listener was running, is not ours to fill.
        if (null === $this->watermark) {
            $this->watermark = $this->events->latestId();
        }

        foreach ($this->events->since($this->watermark) as $event) {
            $this->watermark = max($this->watermark, $event->id);
            array_push($said, ...$this->handle($event, $now));
        }

        foreach ($this->fill->requests() as $request) {
            array_push($said, ...$this->advance($request, $now));
        }

        return $said;
    }

    /**
     * @return string[]
     */
    private function handle(QueueEvent $event, int $now): array
    {
        return match ($event->kind) {
            'lfg_queued' => $this->startDungeon($event, $now),
            'lfg_dungeon' => $this->dungeonFormed($event),
            'lfg_left' => $this->release($event->playerGuid, QueueRequest::DUNGEON, $event->playerName.' left the dungeon finder'),
            'bg_queued' => $this->startBattleground($event, $now),
            'bg_entered' => [$event->playerName.' went into the battleground'],
            'bg_ended' => $this->release($event->playerGuid, QueueRequest::BATTLEGROUND, $event->playerName.' is out of the battleground'),
            'bg_left' => $this->release($event->playerGuid, QueueRequest::BATTLEGROUND, $event->playerName.' left the battleground queue'),
            default => [],
        };
    }

    /**
     * @return string[]
     */
    private function startDungeon(QueueEvent $event, int $now): array
    {
        $player = $this->world->findActorByGuid($event->playerGuid);
        $dungeons = $event->ints('dungeons');

        if (null === $player || [] === $dungeons) {
            return [];
        }

        // The members as the dungeon finder holds them; the player alone when it said nothing.
        $members = $event->members() ?: [$player->guid => DungeonRoles::DAMAGE];
        $wanted = array_filter(DungeonRoles::missing($members));

        // A fresh queue replaces an old one, and its bots go back first.
        $this->release($player->guid, QueueRequest::DUNGEON, null);

        if ([] === $wanted) {
            return [];
        }

        [$min, $max] = self::nearLevel($player->level, $event->levels());

        $this->fill->open($player->guid, QueueRequest::DUNGEON, [
            'dungeons' => $dungeons,
            'faction' => $player->faction()->value,
            'min' => $min,
            'max' => $max,
        ], $wanted, $now);

        return [\sprintf('%s is in the dungeon finder; finding %s', $player->name, self::describe($wanted))];
    }

    /**
     * The group is formed. Bots it took are in the player's party now and the herder leaves
     * party members alone; the ones it did not take go back to the world.
     *
     * @return string[]
     */
    private function dungeonFormed(QueueEvent $event): array
    {
        $party = $this->groups->memberGuidsWith($event->playerGuid);
        $joined = 0;

        foreach ($this->fill->seats($event->playerGuid, QueueRequest::DUNGEON) as $seat) {
            if (!$seat->isTaken()) {
                continue;
            }

            if (\in_array($seat->botGuid, $party, true)) {
                ++$joined;

                continue;
            }

            $this->speech->leaveDungeonFinder($seat->botGuid);
        }

        $this->fill->close($event->playerGuid, QueueRequest::DUNGEON);

        return [\sprintf('%s has a dungeon group, %d of them bots we found', $event->playerName, $joined)];
    }

    /**
     * @return string[]
     */
    private function startBattleground(QueueEvent $event, int $now): array
    {
        $player = $this->world->findActorByGuid($event->playerGuid);
        $bg = $event->int('bg');

        if (null === $player || 0 === $bg) {
            return [];
        }

        $this->release($player->guid, QueueRequest::BATTLEGROUND, null);

        [$min, $max] = $event->levels() ?? [$player->level, $player->level];
        $sides = BattlegroundSides::plan($event->int('max', 10), $event->int('min', 1), \count($event->ints('party')), $this->random);

        $this->fill->open($player->guid, QueueRequest::BATTLEGROUND, [
            'bg' => $bg,
            'faction' => $player->faction()->value,
            'min' => $min,
            'max' => $max,
        ], $sides, $now);

        return [\sprintf(
            '%s is queued for a battleground; bringing %d for their side and %d for the other',
            $player->name,
            $sides['ours'],
            $sides['theirs'],
        )];
    }

    /**
     * Take every bot of one request back out, and forget it.
     *
     * @param string|null $why what to say, or null to do it quietly
     *
     * @return string[]
     */
    private function release(int $playerGuid, string $kind, ?string $why): array
    {
        $request = $this->fill->request($playerGuid, $kind);

        if (null === $request) {
            return [];
        }

        $released = 0;

        foreach ($this->fill->seats($playerGuid, $kind) as $seat) {
            if (!$seat->isTaken()) {
                continue;
            }

            ++$released;

            if (QueueRequest::DUNGEON === $kind) {
                $this->speech->leaveDungeonFinder($seat->botGuid);
            } else {
                $this->speech->leaveBattleground($seat->botGuid, $request->battleground());
            }
        }

        $this->fill->close($playerGuid, $kind);

        return null === $why ? [] : [\sprintf('%s; %d bots back to the world', $why, $released)];
    }

    /**
     * @return string[]
     */
    private function advance(QueueRequest $request, int $now): array
    {
        if ($now - $request->openedAt > self::GIVE_UP_SECONDS) {
            return $this->release($request->playerGuid, $request->kind, 'Nobody came for the queue in time');
        }

        $player = $this->world->findActorByGuid($request->playerGuid);

        // Logged out: the server took them out of every queue, so ours go too.
        if (null === $player || !$player->isOnline) {
            return $this->release($request->playerGuid, $request->kind, null);
        }

        // Seen inside once, and now back out in the world: the match is over. The server module
        // says so too, but this does not depend on it having seen the way out.
        if (QueueRequest::BATTLEGROUND === $request->kind && null !== $request->enteredAt() && $player->position->isOpenWorld()) {
            return $this->release($request->playerGuid, $request->kind, $player->name.' is out of the battleground');
        }

        $this->settle($request, $now);

        if (QueueRequest::BATTLEGROUND === $request->kind) {
            $this->replaceStragglers($request, $player, $now);
        }

        $seats = $this->fill->seats($request->playerGuid, $request->kind);
        $refused = \count(array_filter($seats, static fn (QueueSeat $s): bool => !$s->isTaken()));

        if ($refused >= self::MAX_REFUSALS) {
            return [];
        }

        foreach ($request->wanted as $slot => $wanted) {
            $taken = \count(array_filter($seats, static fn (QueueSeat $s): bool => $s->slot === $slot && $s->isTaken()));

            if ($wanted - $taken > 0) {
                $this->recruit($request, $player, $slot, $wanted - $taken, $seats, $now);
            }
        }

        return [];
    }

    /**
     * Hear back on orders sent, and ask the bots that have finished logging in.
     */
    private function settle(QueueRequest $request, int $now): void
    {
        foreach ($this->fill->seats($request->playerGuid, $request->kind) as $seat) {
            if (QueueSeat::ASKED === $seat->state) {
                $status = $this->speech->statusOf($seat->outboxId);

                if ('done' === $status) {
                    $this->fill->mark($seat->id, QueueSeat::QUEUED);
                } elseif ('failed' === $status || $now - $seat->since > self::ANSWER_SECONDS) {
                    $this->refuse($seat);
                }

                continue;
            }

            if (QueueSeat::WAKING === $seat->state) {
                $bot = $this->world->findActorByGuid($seat->botGuid);

                if (null !== $bot && $bot->isOnline && $now - $seat->since >= self::WAKE_SECONDS) {
                    $this->fill->mark($seat->id, QueueSeat::ASKED, $this->ask($request, $seat->slot, $seat->botGuid), $now);
                } elseif ($now - $seat->since > self::WAKE_GIVE_UP_SECONDS) {
                    $this->refuse($seat);
                }
            }
        }
    }

    /**
     * Recruits still outside a while after the player went in are taken out of the queue and
     * replaced. Noticing that the player is in is enough to start the clock: the moment itself
     * is an event a restarted listener has already missed.
     */
    private function replaceStragglers(QueueRequest $request, Actor $player, int $now): void
    {
        if ($player->position->isOpenWorld()) {
            return;
        }

        $entered = $request->enteredAt();

        if (null === $entered) {
            $this->fill->markEntered($request, $now);

            return;
        }

        $inside = [];
        $waiting = [];

        foreach ($this->fill->seats($request->playerGuid, $request->kind) as $seat) {
            if (QueueSeat::QUEUED !== $seat->state) {
                continue;
            }

            $bot = $this->world->findActorByGuid($seat->botGuid);

            if (null !== $bot && $bot->isOnline && $bot->position->mapId === $player->position->mapId) {
                $inside[] = $seat;
            } else {
                $waiting[] = $seat;
            }
        }

        // Nobody of ours inside means the match is over, not that everyone is lost. Positions
        // are saved every few seconds and not at all during a loading screen, so at the end of
        // a match the bots are already recorded back home while the player still reads as in
        // Warsong Gulch. Taken at face value, that pulled eight bots out of a match they had
        // just won.
        if ([] === $inside || [] === $waiting) {
            return;
        }

        if ($now - ($this->nudged[$request->playerGuid] ?? 0) >= self::NUDGE_SECONDS) {
            $this->nudged[$request->playerGuid] = $now;
            $this->speech->leaveBattleground($waiting[0]->botGuid, $request->battleground());
            $this->speech->joinBattleground($waiting[0]->botGuid, $request->battleground());
        }

        if ($now - $entered < self::STRAGGLER_SECONDS) {
            return;
        }

        foreach ($waiting as $seat) {
            if ($now - $seat->since >= self::STRAGGLER_SECONDS) {
                $this->speech->leaveBattleground($seat->botGuid, $request->battleground());
                $this->refuse($seat);
            }
        }
    }

    /**
     * A bot the server turned away, or that never turned up. One we woke for this goes back to
     * sleep: it was only ever in the world to be signed up.
     */
    private function refuse(QueueSeat $seat): void
    {
        $this->fill->mark($seat->id, QueueSeat::FAILED);

        if ($seat->woken) {
            $this->speech->logout($seat->botGuid);
        }

        $this->logger->info('Queue seat {slot} refused by bot {bot}', ['slot' => $seat->slot, 'bot' => $seat->botGuid]);
    }

    /**
     * Sign up to $open bots for one slot: online ones now, dormant ones logged in to be asked
     * once they have arrived.
     *
     * @param QueueSeat[] $seats
     */
    private function recruit(QueueRequest $request, Actor $player, string $slot, int $open, array $seats, int $now): void
    {
        $theirs = 'theirs' === $slot;
        $faction = $theirs ? $player->faction()->opposing() : Faction::from((string) ($request->detail['faction'] ?? $player->faction()->value));
        $near = $theirs ? null : $player->position;

        $exclude = array_merge($this->fill->botsWithSeats(), [$player->guid], $this->groups->memberGuidsWith($player->guid));

        // The other side of a battleground is only ever woken, at home: one already online is out
        // in the world somewhere, and for the other side "somewhere" is usually our territory.
        $fromTheWorld = !($theirs && QueueRequest::BATTLEGROUND === $request->kind);

        foreach ($this->choices($request, $slot, $open, $seats) as [$classes, $limit]) {
            // Each group's share, never more than is still open after the groups before it.
            $limit = min($limit, $open);

            if ($limit <= 0) {
                return;
            }

            $online = $fromTheWorld ? $this->pool->onlineFree($faction, $request->minLevel(), $request->maxLevel(), $classes, $exclude, $limit, $near) : [];

            foreach ($online as $recruit) {
                $this->fill->seat($player->guid, $request->kind, $slot, $recruit->guid, self::classId($recruit), QueueSeat::ASKED, $this->ask($request, $slot, $recruit->guid), false, $now);
                $exclude[] = $recruit->guid;
                --$open;
                --$limit;
            }

            if ($limit <= 0) {
                continue;
            }

            foreach ($this->pool->dormant($faction, $request->minLevel(), $request->maxLevel(), $classes, $exclude, $limit) as $recruit) {
                $exclude[] = $recruit->guid;

                // A dungeon companion arrives beside the player, as one of the crowd would. A
                // battleground recruit wakes safe at home, where it can wait for its invitation.
                [$at, $zone] = QueueRequest::DUNGEON === $request->kind
                    ? [$player->position, $player->zoneId]
                    : self::assembly($faction);

                if (!$this->pool->place($recruit->guid, $at, $zone)) {
                    continue;
                }

                $this->speech->login($recruit->guid);
                $this->fill->seat($player->guid, $request->kind, $slot, $recruit->guid, self::classId($recruit), QueueSeat::WAKING, 0, true, $now);
                --$open;
            }
        }
    }

    /**
     * Which classes to look among for a slot, in order, and how many from each.
     *
     * @param QueueSeat[] $seats
     *
     * @return list<array{CharacterClass[], int}>
     */
    private function choices(QueueRequest $request, string $slot, int $open, array $seats): array
    {
        if (QueueRequest::DUNGEON === $request->kind) {
            return match ($slot) {
                'tank' => [[self::TANKS, $open]],
                'healer' => [[self::HEALERS, $open]],
                // Pure damage dealers first: a hybrid may well be specced to tank or heal, and
                // the module turns those away for a damage place.
                default => [[self::PURE_DAMAGE, $open], [[], $open]],
            };
        }

        // A battleground side wants a healer or two among it. Nothing checks their spec here: a
        // battleground has no roles to sign up for, and a priest who only smites still dies less.
        $healerIds = array_map(static fn (CharacterClass $c): int => $c->value, self::HEALERS);
        $healers = \count(array_filter($seats, static fn (QueueSeat $s): bool => $s->slot === $slot && $s->isTaken() && \in_array($s->classId, $healerIds, true)));
        $shortOfHealers = max(0, (int) round(($request->wanted[$slot] ?? 0) * self::HEALERS_PER_SIDE) - $healers);

        return $shortOfHealers > 0
            ? [[self::HEALERS, min($open, $shortOfHealers)], [[], $open]]
            : [[[], $open]];
    }

    private function ask(QueueRequest $request, string $slot, int $botGuid): int
    {
        return QueueRequest::DUNGEON === $request->kind
            ? $this->speech->joinDungeonFinder($botGuid, $slot, $request->dungeons())
            : $this->speech->joinBattleground($botGuid, $request->battleground());
    }

    /**
     * @return array{Position, int} where, and in which zone
     */
    private static function assembly(Faction $faction): array
    {
        $spot = self::ASSEMBLY[$faction->value];

        return [new Position($spot['x'], $spot['y'], $spot['z'], $spot['map']), $spot['zone']];
    }

    private static function classId(Recruit $recruit): int
    {
        return $recruit->class->value ?? 0;
    }

    /**
     * Near the player's level, within what the dungeons allow.
     *
     * @param array{int, int}|null $allowed
     *
     * @return array{int, int}
     */
    private static function nearLevel(int $level, ?array $allowed): array
    {
        $min = max(1, $level - self::LEVEL_TOLERANCE);
        $max = $level + self::LEVEL_TOLERANCE;

        if (null !== $allowed && max($min, $allowed[0]) <= min($max, $allowed[1])) {
            return [max($min, $allowed[0]), min($max, $allowed[1])];
        }

        return [$min, $max];
    }

    /**
     * @param array<string, int> $wanted
     */
    private static function describe(array $wanted): string
    {
        $parts = [];

        foreach ($wanted as $slot => $count) {
            $parts[] = match ($slot) {
                'tank' => 'a tank',
                'healer' => 'a healer',
                default => 1 === $count ? 'a damage dealer' : $count.' damage dealers',
            };
        }

        return implode(', ', $parts);
    }
}
