<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Removes old journal entries and sent notifications, then reclaims the space.
 *
 * Replaces data/prune-db.php. Runs monthly from the cron dispatcher.
 */
class JarPrune extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:prune';
    protected $description = 'Prunes old journal entries and sent notifications and runs VACUUM.';
    protected $usage       = 'jar:prune';

    public function run(array $params)
    {
        if (! \App\Libraries\DatabasePath::exists()) {
            CLI::error('The database file does not exist.');

            return EXIT_ERROR;
        }

        $db     = db_connect();
        $config = config('Jar');

        $tables = [
            'journal'       => ['column' => 'created_at', 'condition' => 'created_at < ?', 'days' => $config->journalRetentionDays],
            'notifications' => ['column' => 'sent_at', 'condition' => 'sent_at IS NOT NULL AND sent_at < ?', 'days' => $config->notificationRetentionDays],
        ];

        try {
            foreach ($tables as $table => $retention) {
                if (! $db->tableExists($table)) {
                    CLI::write("Skipping missing table: {$table}");

                    continue;
                }

                $columns = array_column($db->query("PRAGMA table_info({$table})")->getResultArray(), 'name');
                if (! in_array($retention['column'], $columns, true)) {
                    throw new \RuntimeException("Table {$table} is missing the column {$retention['column']}");
                }
            }

            $db->transBegin();

            foreach ($tables as $table => $retention) {
                if (! $db->tableExists($table)) {
                    continue;
                }

                $db->query(
                    'DELETE FROM ' . $table . ' WHERE ' . $retention['condition'],
                    [date('Y-m-d H:i:s', strtotime('-' . $retention['days'] . ' days'))]
                );

                CLI::write('Pruned ' . $db->affectedRows() . ' rows from ' . $table);
            }

            $db->transCommit();

            // VACUUM needs free disk space roughly equal to the database size.
            $db->query('VACUUM');
            CLI::write('Database vacuum completed');
        } catch (Throwable $error) {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }

            CLI::error($error->getMessage());

            return EXIT_ERROR;
        }

        return EXIT_SUCCESS;
    }
}
