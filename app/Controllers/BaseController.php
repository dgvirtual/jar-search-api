<?php

namespace App\Controllers;

use App\Database\JarSqlite3\Connection;
use CodeIgniter\Controller;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * BaseController provides a convenient place for loading components
 * and performing functions that are needed by all your controllers.
 *
 * Extend this class in any new controllers:
 * ```
 *     class Home extends BaseController
 * ```
 *
 * For security, be sure to declare any new methods as protected or private.
 */
abstract class BaseController extends Controller
{
    /**
     * Helper groups loaded for every controller.
     *
     * @var list<string>
     */
    protected $helpers = ['url', 'search'];

    /**
     * @param CLIRequest|IncomingRequest $request
     *
     * @return void
     */
    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        // Caution: Do not edit this line.
        parent::initController($request, $response, $logger);
    }

    /**
     * Whether the SQLite database file exists.
     *
     * A missing file means the application has not been initialised yet, so
     * the user is sent to the import page.
     */
    protected function databaseExists(): bool
    {
        return is_file($this->databasePath());
    }

    /**
     * Absolute path of the SQLite database file.
     */
    protected function databasePath(): string
    {
        $database = (string) config('Database')->default['database'];

        if ($database !== ':memory:' && ! str_contains($database, DIRECTORY_SEPARATOR)) {
            return WRITEPATH . $database;
        }

        return $database;
    }

    /**
     * The application database connection.
     */
    protected function connection(): Connection
    {
        /** @var Connection $db */
        $db = db_connect();

        return $db;
    }

    /**
     * Seconds the request has been running, as reported by the API.
     */
    protected function executionTime(): float
    {
        $db = db_connect();

        return $db instanceof Connection ? $db->getExecutionTime() : 0.0;
    }

    /**
     * Raw connection, for the places that use the framework API only.
     */
    protected function rawConnection(): BaseConnection
    {
        return db_connect();
    }
}
