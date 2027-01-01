<?php

namespace App\Database\JarSqlite3;

use CodeIgniter\Database\SQLite3\Forge as SQLite3Forge;

/**
 * Forge for the application database driver.
 *
 * Nothing is changed compared to the stock SQLite3 forge; the class only
 * exists because the framework looks up Forge and Utils next to the
 * connection class of a custom driver.
 */
class Forge extends SQLite3Forge
{
}
