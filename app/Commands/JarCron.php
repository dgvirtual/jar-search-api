<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Hourly cron dispatcher (replaces data/cron.php).
 *
 * One crontab entry runs this command every hour and it decides which jobs are
 * due, so the actual schedule lives in code where it can be versioned.
 */
class JarCron extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:cron';
    protected $description = 'Runs the maintenance jobs that are due at this hour.';
    protected $usage       = 'jar:cron';

    public function run(array $params)
    {
        $lock = fopen(WRITEPATH . 'cron.lock', 'c');

        if ($lock === false) {
            CLI::error('Could not open the cron lock file.');

            return EXIT_ERROR;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('Another cron run is active.');

            return EXIT_SUCCESS;
        }

        try {
            $hour       = (int) date('G');
            $weekday    = (int) date('N');
            $dayOfMonth = (int) date('j');

            foreach ($this->jobs($hour, $weekday, $dayOfMonth) as [$command, $name]) {
                log_message('info', 'Cron job starting: ' . $name);
                command($command);
                log_message('info', 'Cron job finished: ' . $name);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return EXIT_SUCCESS;
    }

    /**
     * Jobs due at the given moment.
     *
     * @return list<array{0: string, 1: string}> command and job name
     */
    private function jobs(int $hour, int $weekday, int $dayOfMonth): array
    {
        $jobs = [];

        if ($hour === 4 && $dayOfMonth === 1) {
            $jobs[] = ['jar:prune', 'database-maintenance'];
        }

        // Night: refresh the index of the published journals and import the
        // names of individual enterprises from the next batch of old journals
        // (newest first, ten journals per night).
        if ($hour === 3) {
            $jobs[] = ['jar:journal-index', 'journal-index'];
            $jobs[] = ['jar:journal-backfill --limit 10', 'journal-backfill'];
        }

        // Workdays: pick up the daily open data of the registry.
        if ($hour === 0 && $weekday >= 1 && $weekday <= 5) {
            $jobs[] = ['jar:import persons checkifnew', 'persons'];
            $jobs[] = ['jar:import persons checkifnew unreg', 'persons-unregistered'];
            $jobs[] = ['jar:import forms checkifnew', 'forms'];
            $jobs[] = ['jar:import statuses checkifnew', 'statuses'];
        }

        // Journal entries are published during the working day.
        if ($hour >= 9 && $hour <= 14) {
            $jobs[] = ['jar:journal report sendemail', 'journal'];
        }

        if ($hour === 23) {
            $jobs[] = ['jar:scrape update', 'individual-update'];
            // Refreshes writable/individual.csv, the file the public download
            // endpoint serves, once a day after the nightly harvest.
            $jobs[] = ['jar:scrape export', 'individual-export'];
            $jobs[] = ['jar:scrape report sendemail', 'daily-report'];
        }

        return $jobs;
    }
}
