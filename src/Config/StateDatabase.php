<?php

declare(strict_types=1);

namespace App\Config;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Our own state, in one SQLite file: settings, what companions remember, their personalities,
 * who speaks for a party, and who is being kept for whom. Kept apart from AzerothCore's databases
 * — the server knows nothing about it.
 *
 * Every table is declared here, once. On first use the file is compared with these declarations
 * and whatever is missing is created, or altered to match. Nothing is ever dropped: a table this
 * code no longer declares is left alone rather than deleted with its data.
 */
final class StateDatabase
{
    private bool $ready = false;

    public function __construct(
        #[Target('state')]
        private readonly Connection $connection,
        /** The file behind the connection, so its folder can be made; null in memory. */
        #[Autowire('%anm.state_file%')]
        private readonly ?string $file = null,
    ) {
    }

    /**
     * The connection, with every table in place.
     */
    public function connection(): Connection
    {
        if (!$this->ready) {
            $this->synchronise();
            $this->ready = true;
        }

        return $this->connection;
    }

    /**
     * @return array<non-empty-string, Table> keyed by table name
     */
    public static function tables(): array
    {
        $tables = [
            // `key` is reserved in some SQLite builds, hence key_.
            'setting' => self::table('setting', [self::text('key_'), self::text('value')], ['key_']),

            // Keyed on guid, not name. A rename keeps the guid and changes the name, so a
            // name-keyed request would be orphaned silently: the companion simply never turns up.
            // The name is kept alongside for display only.
            'companion_request' => self::table('companion_request', [
                self::integer('for_guid'),
                self::text('for_character'),
                self::integer('bot_guid'),
                self::text('bot_name'),
                self::text('wanted'),
                self::text('asked_at'),
            ], ['for_guid', 'bot_guid']),

            'conversation' => self::table('conversation', [
                self::integer('id', autoincrement: true),
                self::integer('bot_guid'),
                self::integer('player_guid'),
                self::text('speaker'),
                self::text('message'),
                self::text('said_at'),
            ], ['id'], ['idx_conversation_pair' => ['bot_guid', 'player_guid', 'id']]),

            'scene' => self::table('scene', [
                self::integer('id', autoincrement: true),
                self::text('scene_key'),
                self::integer('speaker_guid'),
                self::text('speaker'),
                self::text('message'),
                self::text('said_at'),
            ], ['id'], ['idx_scene' => ['scene_key', 'id']]),

            'affinity' => self::table('affinity', [
                self::integer('bot_guid'),
                self::integer('player_guid'),
                self::integer('exchanges', default: 0),
                self::text('last_seen'),
            ], ['bot_guid', 'player_guid']),

            'party_member' => self::table('party_member', [
                self::text('party_key'),
                self::integer('bot_guid'),
                self::text('first_seen'),
            ], ['party_key', 'bot_guid']),

            'party_voice' => self::table('party_voice', [
                self::text('party_key'),
                self::integer('bot_guid'),
                self::text('bot_name'),
            ], ['party_key']),

            'personality' => self::table('personality', [
                self::integer('bot_guid'),
                self::text('warmth'),
                self::text('manner'),
                self::text('humour'),
                self::text('pride'),
                self::text('quirk'),
                self::text('rolled_at'),
            ], ['bot_guid']),

            // A player waiting for a dungeon or a battleground, and the places still to fill.
            // `detail` and `wanted` are JSON: what was asked for, and how many of each slot.
            'queue_request' => self::table('queue_request', [
                self::integer('player_guid'),
                self::text('kind'),
                self::text('detail'),
                self::text('wanted'),
                self::integer('opened_at'),
            ], ['player_guid', 'kind']),

            // A bot signed up on their behalf: waking (logging in), asked (the order is with the
            // server), queued, or failed. Failed rows stay until the request closes, so nobody
            // who refused is asked twice.
            'queue_seat' => self::table('queue_seat', [
                self::integer('id', autoincrement: true),
                self::integer('player_guid'),
                self::text('kind'),
                self::text('slot'),
                self::integer('bot_guid'),
                self::integer('class_id', default: 0),
                self::text('state'),
                self::integer('outbox_id', default: 0),
                self::integer('woken', default: 0),
                self::integer('since'),
            ], ['id'], ['idx_queue_seat' => ['player_guid', 'kind']]),
        ];

        return $tables;
    }

    private function synchronise(): void
    {
        // SQLite creates the file, but not the folder it goes in, and a fresh clone may not have
        // run anything that makes var/ yet.
        if (null !== $this->file && !is_dir($dir = \dirname($this->file))) {
            mkdir($dir, 0o775, true);
        }

        $manager = $this->connection->createSchemaManager();
        $comparator = $manager->createComparator();

        foreach (self::tables() as $name => $table) {
            if (!$manager->tableExists($name)) {
                try {
                    $manager->createTable($table);
                } catch (TableExistsException) {
                    // Another process — the listener and the MCP server share this file — got
                    // there first. Its table is the same one.
                }

                continue;
            }

            $diff = $comparator->compareTables($manager->introspectTableByUnquotedName($name), $table);

            if (!$diff->isEmpty()) {
                $manager->alterTable($diff);
            }
        }
    }

    /**
     * @param non-empty-string                                          $name
     * @param list<Column>                                              $columns
     * @param non-empty-list<non-empty-string>                          $primaryKey
     * @param array<non-empty-string, non-empty-list<non-empty-string>> $indexes    index name => columns
     */
    private static function table(string $name, array $columns, array $primaryKey, array $indexes = []): Table
    {
        $editor = Table::editor()
            ->setUnquotedName($name)
            ->setColumns(...$columns)
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames(...$primaryKey)->create());

        foreach ($indexes as $indexName => $indexColumns) {
            $editor->addIndex(Index::editor()->setUnquotedName($indexName)->setUnquotedColumnNames(...$indexColumns)->create());
        }

        return $editor->create();
    }

    /**
     * @param non-empty-string $name
     */
    private static function text(string $name): Column
    {
        return Column::editor()->setUnquotedName($name)->setTypeName(Types::TEXT)->create();
    }

    /**
     * @param non-empty-string $name
     */
    private static function integer(string $name, bool $autoincrement = false, ?int $default = null): Column
    {
        $editor = Column::editor()->setUnquotedName($name)->setTypeName(Types::INTEGER)->setAutoincrement($autoincrement);

        if (null !== $default) {
            $editor->setDefaultValue($default);
        }

        return $editor->create();
    }
}
