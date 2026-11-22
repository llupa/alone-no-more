<?php

declare(strict_types=1);

namespace App\Roleplay\Personality;

use App\Config\StateDatabase;
use App\World\Model\Actor;
use Doctrine\DBAL\Connection;

/**
 * The personality a companion was given the first time you met them, kept.
 *
 * The roll is already seeded by guid, so this is not needed to make a character stable within a
 * version — it is needed to make them stable *across* versions. Add a quirk to the list or
 * reweight a race, and every bot in the world would quietly become someone else; a companion you
 * have travelled with for a week turning into a different person is the worst kind of bug,
 * because nothing breaks and you just stop trusting it.
 *
 * So the roll happens once, on first meeting, and is written down.
 */
final class PersonalityStore
{
    /** @var array<int, Personality> */
    private array $known = [];

    public function __construct(
        private readonly PersonalityRoller $roller,
        private readonly StateDatabase $state,
    ) {
    }

    public function of(Actor $bot): Personality
    {
        if (isset($this->known[$bot->guid])) {
            return $this->known[$bot->guid];
        }

        $stored = $this->connection()->fetchAssociative(
            'SELECT warmth, manner, humour, pride, quirk FROM personality WHERE bot_guid = :guid',
            ['guid' => $bot->guid],
        );

        if (false !== $stored) {
            return $this->known[$bot->guid] = new Personality(
                Warmth::from((string) $stored['warmth']),
                Manner::from((string) $stored['manner']),
                Humour::from((string) $stored['humour']),
                Pride::from((string) $stored['pride']),
                (string) $stored['quirk'],
            );
        }

        $rolled = $this->roller->roll($bot);

        $this->connection()->executeStatement(
            'INSERT INTO personality (bot_guid, warmth, manner, humour, pride, quirk, rolled_at)
             VALUES (:guid, :warmth, :manner, :humour, :pride, :quirk, :at)
             ON CONFLICT DO NOTHING',
            [
                'guid' => $bot->guid,
                'warmth' => $rolled->warmth->value,
                'manner' => $rolled->manner->value,
                'humour' => $rolled->humour->value,
                'pride' => $rolled->pride->value,
                'quirk' => $rolled->quirk,
                'at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );

        return $this->known[$bot->guid] = $rolled;
    }

    private function connection(): Connection
    {
        return $this->state->connection();
    }
}
