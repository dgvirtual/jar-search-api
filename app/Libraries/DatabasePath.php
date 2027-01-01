<?php

namespace App\Libraries;

/**
 * Resolves the configured SQLite database file.
 *
 * A relative file name is resolved inside writable/ by the SQLite3 driver, so
 * the same rule has to be used everywhere the file itself is checked.
 */
class DatabasePath
{
    /**
     * Absolute path of the database configured in Config\Database.
     */
    public static function current(): string
    {
        return self::resolve((string) config('Database')->default['database']);
    }

    /**
     * Whether the database file exists.
     */
    public static function exists(): bool
    {
        return is_file(self::current());
    }

    /**
     * Absolute path of a database name taken from the configuration.
     */
    public static function resolve(string $database): string
    {
        if ($database === ':memory:' || str_contains($database, DIRECTORY_SEPARATOR)) {
            return $database;
        }

        return WRITEPATH . $database;
    }
}
