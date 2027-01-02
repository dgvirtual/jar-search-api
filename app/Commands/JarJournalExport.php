<?php

namespace App\Commands;

use App\Models\IndividualModel;
use App\Models\JournalPublicationModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Writes what the journal backfill produced to two CSV files, so that another
 * installation can take it over with `jar:journal-import`.
 *
 * The archive is best read in bulk somewhere else (the development machine, on
 * a different IP address than the production server) and the result carried to
 * production instead of downloading three thousand journals there.
 *
 * Files written into the directory:
 *   journal-names.csv     ja_kodas|ja_pavadinimas|tikr_statusas|tikr_data
 *   journal-journals.csv  oid|published_on|number|processed_at|note
 *
 * The first holds every harvested name (the import only fills persons that
 * still have no name), the second the journals already processed here.
 */
class JarJournalExport extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:journal-export';
    protected $description = 'Writes the harvested names and the processed journals to CSV files.';
    protected $usage       = 'jar:journal-export [--dir DIR]';
    protected $options     = [
        '--dir' => 'Directory for the CSV files (default writable/journal-export).',
    ];

    public function run(array $params)
    {
        $dir = $this->option($params, 'dir') ?? WRITEPATH . 'journal-export';
        $dir = rtrim($dir, '/');

        if (! is_dir($dir) && ! mkdir($dir, 0o775, true) && ! is_dir($dir)) {
            CLI::error('Could not create the directory ' . $dir);

            return EXIT_ERROR;
        }

        $names    = (new IndividualModel())->exportNamesToCsv($dir . '/journal-names.csv');
        $journals = (new JournalPublicationModel())->exportProcessedToCsv($dir . '/journal-journals.csv');

        CLI::write(sprintf('Exported %d names and %d processed journals to %s', $names, $journals, $dir));
        CLI::write('  ' . $dir . '/journal-names.csv      names (ja_kodas|ja_pavadinimas|tikr_statusas|tikr_data)');
        CLI::write('  ' . $dir . '/journal-journals.csv   processed journals (oid|published_on|number|processed_at|note)');

        return EXIT_SUCCESS;
    }

    /**
     * Reads a string option, given as `--dir value` or `--dir=value`.
     */
    private function option(array $params, string $name): ?string
    {
        $value = $params[$name] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        foreach ($params as $param) {
            if (is_string($param) && preg_match('/^--' . preg_quote($name, '/') . '=(.+)$/', $param, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }
}
