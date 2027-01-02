<?php

namespace App\Commands;

use App\Models\IndividualModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * One-off migration: settles the wording of the "the registry has no documents
 * for this person" rows of the `individual` table.
 *
 * Before the status was named after what was actually observed — an empty
 * registry document page, `docpage empty` — the same answer was stored as
 * `Not found`, and for a while as `Not found (liquidated)`, which mixed the
 * observation up with the conclusion. Rows like
 * `122319891 | NULL | Not found | 2027-01-02` are renamed here.
 *
 * Whether a person is checked again is not a property of the status: the
 * scraper queue leaves out a liquidated person whose document page is empty
 * (the registry will never add a document for it) and keeps an active person
 * with an empty page. That rule lives in IndividualModel::targetCondition(),
 * so this command only renames statuses.
 *
 * Without `--apply` the command only lists the rows it would rename.
 * Idempotent: renamed rows no longer match the selection.
 */
class JarMigrateDocpageEmpty extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:migrate-docpage-empty';
    protected $description = 'Renames the old "Not found" statuses of the individual table to "docpage empty".';
    protected $usage       = 'jar:migrate-docpage-empty [--apply] [--quiet]';
    protected $options     = [
        '--apply' => 'Write the new status. Without it the rows are only listed.',
        '--quiet' => 'Print only the summary line instead of the list of persons.',
    ];

    public function run(array $params)
    {
        $model = new IndividualModel();
        $apply = array_key_exists('apply', $params) || in_array('--apply', $params, true);
        $quiet = array_key_exists('quiet', $params) || in_array('--quiet', $params, true);
        $rows  = $model->legacyEmptyStatusRows();

        if ($rows === []) {
            CLI::write('Every row already uses the "' . IndividualModel::STATUS_DOCPAGE_EMPTY . '" status.');

            return EXIT_SUCCESS;
        }

        CLI::write(sprintf(
            'Rows with an old "no data" status: %d',
            count($rows)
        ), 'yellow');

        if (! $quiet) {
            $lines = [];
            foreach ($rows as $row) {
                $lines[] = sprintf(
                    '  %s  %s  %s  %s',
                    $row['ja_kodas'],
                    $row['ja_pavadinimas'] ?? '-',
                    $row['tikr_statusas'],
                    $row['tikr_data'] ?? '-'
                );
            }

            CLI::write(implode("\n", $lines));
        }

        if (! $apply) {
            CLI::write('Dry run. Re-run with --apply to rename them to "' . IndividualModel::STATUS_DOCPAGE_EMPTY . '".');

            return EXIT_SUCCESS;
        }

        $renamed = $model->migrateLegacyEmptyStatuses();

        CLI::write(sprintf('Renamed %d row(s) to "%s".', $renamed, IndividualModel::STATUS_DOCPAGE_EMPTY), 'green');

        return EXIT_SUCCESS;
    }
}
