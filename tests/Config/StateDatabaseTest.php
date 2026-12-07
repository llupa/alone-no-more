<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\StateDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Our own SQLite state, declared once and brought into line on first use.
 *
 * What matters most is what it must not do: touch a file that is already right, or drop a table
 * it does not know — the live file holds every companion's memory of the player.
 */
#[CoversClass(StateDatabase::class)]
final class StateDatabaseTest extends TestCase
{
    /**
     * The tables as the stores created them, by hand, before the schema was declared. A live file
     * made by those statements must be left exactly as it is.
     */
    private const HAND_WRITTEN = [
        'CREATE TABLE setting (key_ TEXT PRIMARY KEY, value TEXT NOT NULL)',
        'CREATE TABLE companion_request (for_guid INTEGER NOT NULL, for_character TEXT NOT NULL, bot_guid INTEGER NOT NULL, bot_name TEXT NOT NULL, wanted TEXT NOT NULL, asked_at TEXT NOT NULL, PRIMARY KEY (for_guid, bot_guid))',
        'CREATE TABLE conversation (id INTEGER PRIMARY KEY AUTOINCREMENT, bot_guid INTEGER NOT NULL, player_guid INTEGER NOT NULL, speaker TEXT NOT NULL, message TEXT NOT NULL, said_at TEXT NOT NULL)',
        'CREATE INDEX idx_conversation_pair ON conversation (bot_guid, player_guid, id)',
        'CREATE TABLE scene (id INTEGER PRIMARY KEY AUTOINCREMENT, scene_key TEXT NOT NULL, speaker_guid INTEGER NOT NULL, speaker TEXT NOT NULL, message TEXT NOT NULL, said_at TEXT NOT NULL)',
        'CREATE INDEX idx_scene ON scene (scene_key, id)',
        'CREATE TABLE affinity (bot_guid INTEGER NOT NULL, player_guid INTEGER NOT NULL, exchanges INTEGER NOT NULL DEFAULT 0, last_seen TEXT NOT NULL, PRIMARY KEY (bot_guid, player_guid))',
        'CREATE TABLE party_member (party_key TEXT NOT NULL, bot_guid INTEGER NOT NULL, first_seen TEXT NOT NULL, PRIMARY KEY (party_key, bot_guid))',
        'CREATE TABLE party_voice (party_key TEXT PRIMARY KEY, bot_guid INTEGER NOT NULL, bot_name TEXT NOT NULL)',
        'CREATE TABLE personality (bot_guid INTEGER PRIMARY KEY, warmth TEXT NOT NULL, manner TEXT NOT NULL, humour TEXT NOT NULL, pride TEXT NOT NULL, quirk TEXT NOT NULL, rolled_at TEXT NOT NULL)',
    ];

    public function testAnEmptyDatabaseGetsEveryTable(): void
    {
        $connection = (new StateDatabase($this->memory()))->connection();

        // SQLite lists tables by name, not in the order they were declared, so compare as sets.
        $declared = array_keys(StateDatabase::tables());
        sort($declared);

        self::assertSame($declared, array_values(array_diff($this->tableNames($connection), ['sqlite_sequence'])));
    }

    /**
     * Rows still go in and come out the way the stores expect: ids count up by themselves and
     * a count starts at nothing.
     */
    public function testTheTablesBehaveAsTheStoresExpect(): void
    {
        $connection = (new StateDatabase($this->memory()))->connection();

        $connection->insert('conversation', ['bot_guid' => 1, 'player_guid' => 2, 'speaker' => 'Anduril', 'message' => 'Aye.', 'said_at' => 'now']);
        $connection->insert('conversation', ['bot_guid' => 1, 'player_guid' => 2, 'speaker' => 'Klemprime', 'message' => 'Good.', 'said_at' => 'now']);
        $connection->executeStatement("INSERT INTO affinity (bot_guid, player_guid, last_seen) VALUES (1, 2, 'now')");

        self::assertSame([1, 2], array_map(intval(...), $connection->fetchFirstColumn('SELECT id FROM conversation ORDER BY id')));
        self::assertSame(0, (int) $connection->fetchOne('SELECT exchanges FROM affinity'));
    }

    public function testAFileMadeByTheOldHandWrittenTablesIsLeftExactlyAsItIs(): void
    {
        $connection = $this->memory();

        foreach (self::HAND_WRITTEN as $statement) {
            $connection->executeStatement($statement);
        }

        $connection->insert('setting', ['key_' => 'herd_target', 'value' => '50']);
        $before = $this->schemaOf($connection);

        (new StateDatabase($connection))->connection();

        // Tables declared since are added alongside; the ones that were there stay as they were.
        self::assertSame($before, array_slice(array_values(array_intersect($this->schemaOf($connection), $before)), 0, count($before)), 'not one table rebuilt');
        self::assertSame('50', $connection->fetchOne("SELECT value FROM setting WHERE key_ = 'herd_target'"));
    }

    public function testATableItDoesNotDeclareIsNeverDropped(): void
    {
        $connection = $this->memory();
        $connection->executeStatement('CREATE TABLE notes_from_elsewhere (line TEXT)');
        $connection->executeStatement("INSERT INTO notes_from_elsewhere (line) VALUES ('still here')");

        (new StateDatabase($connection))->connection();

        self::assertSame('still here', $connection->fetchOne('SELECT line FROM notes_from_elsewhere'));
    }

    public function testOnlyWhatIsMissingIsAdded(): void
    {
        $connection = $this->memory();
        $connection->executeStatement(self::HAND_WRITTEN[0]);
        $connection->insert('setting', ['key_' => 'herding', 'value' => 'on']);

        (new StateDatabase($connection))->connection();

        self::assertContains('personality', $this->tableNames($connection));
        self::assertSame('on', $connection->fetchOne("SELECT value FROM setting WHERE key_ = 'herding'"));
    }

    /**
     * A fresh clone may not have a var/ folder yet. SQLite makes the file, but not its folder.
     */
    public function testTheFoldersForANewFileAreMade(): void
    {
        $root = sys_get_temp_dir().'/anm-state-'.bin2hex(random_bytes(6));
        $file = $root.'/var/nested/anm.sqlite';

        try {
            $state = new StateDatabase(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]), $file);
            $state->connection()->insert('setting', ['key_' => 'k', 'value' => 'v']);

            self::assertFileExists($file);
        } finally {
            @unlink($file);
            @rmdir(\dirname($file));
            @rmdir(\dirname($file, 2));
            @rmdir($root);
        }
    }

    private function memory(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    /**
     * @return list<string>
     */
    private function tableNames(Connection $connection): array
    {
        return array_map(strval(...), $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"));
    }

    /**
     * @return list<string>
     */
    private function schemaOf(Connection $connection): array
    {
        return array_map(strval(...), $connection->fetchFirstColumn('SELECT sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name'));
    }
}
