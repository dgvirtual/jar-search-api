<?php

namespace App\Commands;

use App\Models\IndividualModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * One-off migration: writes off the liquidated persons that have no registry
 * page, so that the harvester does not check them again.
 *
 * The registry publishes no preview page for a liquidated (deregistered)
 * person. When such a person was scraped before the harvester knew about
 * liquidation, the answer was stored as `Not found` with an empty name — for
 * example `122319891 | NULL | Not found | 2027-01-02` — and the person stayed
 * in the queue forever. The command lists those rows and marks them as
 * `Not found (liquidated)`, which takes them out of the queue for good.
 *
 * Without `--apply` the command only lists what it would change.
 *
 * Idempotent: the marked rows no longer match the selection.
 */
class JarMarkLiquidated extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:mark-liquidated';
    protected $description = 'Lists the liquidated persons without a registry page and takes them out of the scrape queue.';
    protected $usage       = 'jar:mark-liquidated [--apply] [--quiet]';
    protected $options     = [
        '--apply' => 'Write the new status. Without it the rows are only listed.',
        '--quiet' => 'Print only the summary line instead of the list of persons.',
    ];

    public function run(array $params)
    {
        $model   = new IndividualModel();
        $apply   = array_key_exists('apply', $params) || in_array('--apply', $params, true);
        $quiet   = array_key_exists('quiet', $params) || in_array('--quiet', $params, true);
        $targets = $model->liquidatedNotFoundTargets();

        if ($targets === []) {
            CLI::write('No liquidated person is waiting with a "Not found" result.');

            return EXIT_SUCCESS;
        }

        CLI::write(sprintf(
            'Liquidated persons with an empty name and a "Not found" result: %d',
            count($targets)
        ), 'yellow');

        if (! $quiet) {
            $lines = [];
            foreach ($targets as $row) {
                $lines[] = sprintf('  %s  %s  %s', $row['ja_kodas'], $row['tikr_statusas'], $row['tikr_data'] ?? '-');
            }

            CLI::write(implode("\n", $lines));
        }

        if (! $apply) {
            CLI::write('Dry run. Re-run with --apply to mark them as "' . IndividualModel::STATUS_NOT_FOUND_LIQUIDATED . '".');

            return EXIT_SUCCESS;
        }

        $marked = $model->markLiquidatedNotFoundTargets();

        CLI::write(sprintf('Marked %d row(s) as "%s".', $marked, IndividualModel::STATUS_NOT_FOUND_LIQUIDATED), 'green');

        return EXIT_SUCCESS;
    }
}
