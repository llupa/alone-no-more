<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config\StateDatabase;
use Doctrine\DBAL\DriverManager;

/**
 * Our own state, in memory: the real schema, nothing on disk, nothing to clean up.
 *
 * Stores that should see each other's rows in a test must be given the same instance — a second
 * in-memory connection is a second, empty database.
 */
final class InMemoryState
{
    public static function create(): StateDatabase
    {
        return new StateDatabase(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }
}
