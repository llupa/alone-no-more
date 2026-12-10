<?php

declare(strict_types=1);

namespace App\Tests\Herding;

use App\Config\Settings;
use App\Herding\BotRoster;
use App\Herding\BotStager;
use App\Herding\PlacementPoints;
use App\Knowledge\Dbc\AreaNames;
use App\Tests\InMemoryState;
use App\World\Chat\BotSpeechDispatcher;
use App\World\GroupRepositoryInterface;
use App\World\Outbox;
use App\World\WorldGatewayInterface;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Setting the crowd about its business once it has arrived.
 */
#[CoversClass(BotStager::class)]
final class BotStagerRouseTest extends TestCase
{
    /**
     * mod-playerbots ignores any order that does not start with its command prefix, console
     * orders included. Sent bare, every bot the herder brought in stood where it was placed.
     */
    public function testTheCrowdsOrdersCarryTheCommandPrefix(): void
    {
        $sent = [];
        $world = $this->createStub(WorldGatewayInterface::class);
        $world->method('execute')->willReturnCallback(static function (string $command) use (&$sent): string {
            $sent[] = $command;

            return '';
        });

        $connection = $this->createStub(Connection::class);

        $stager = new BotStager(
            new BotRoster($connection),
            new PlacementPoints($connection),
            new BotSpeechDispatcher(new Outbox($connection)),
            $this->createStub(GroupRepositoryInterface::class),
            new AreaNames('/nonexistent'),
            $world,
            new Settings(InMemoryState::create()),
            commandPrefix: '-',
        );

        $stager->rouse(['Beatarie']);

        self::assertSame(['playerbots exec Beatarie -nc +new rpg', 'playerbots exec Beatarie -grind'], $sent);
    }
}
