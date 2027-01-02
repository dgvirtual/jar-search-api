<?php

namespace App\Commands;

use App\Models\IndividualModel;
use App\Models\JournalPublicationModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Takes over what `jar:journal-export` wrote on another installation.
 *
 * The journal archive is read in bulk on the development machine; the two CSV
 * files travel to the server and are applied here. The names follow the same
 * rule as everywhere else — a person that already has a name is left alone, so
 * importing the same file twice changes nothing — and the processed journals
 * are marked here too, so this database does not download them again.
 */
class JarJournalImport extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:journal-import';
    protected $description = 'Applies the names and the processed journals of a journal export.';
    protected $usage       = 'jar:journal-import [--dir DIR]';
    protected $options     = [
        '--dir' => 'Directory with the CSV files (default writable/journal-export).',
    ];

    public function run(array $params)
    {
        $dir = rtrim($this->option($params, 'dir') ?? WRITEPATH . 'journal-export', '/');

        $namesFile    = $dir . '/journal-names.csv';
        $journalsFile = $dir . '/journal-journals.csv';

        if (! is_file($namesFile) && ! is_file($journalsFile)) {
            CLI::error('Neither journal-names.csv nor journal-journals.csv found in ' . $dir);

            return EXIT_ERROR;
        }

        $individuals  = new IndividualModel();
        $publications = new JournalPublicationModel();
        $publications->ensureSchema();

        $names  = 0;
        $stored = 0;

        if (is_file($namesFile)) {
            foreach ($this->readCsv($namesFile) as $row) {
                $names++;

                if ($individuals->storeJournalName((int) $row['ja_kodas'], (string) $row['ja_pavadinimas'])) {
                    $stored++;
                }
            }
        } else {
            CLI::write('No journal-names.csv in ' . $dir, 'yellow');
        }

        $marked  = 0;
        $skipped = 0;

        if (is_file($journalsFile)) {
            $result  = $publications->importProcessed($this->readCsv($journalsFile));
            $marked  = $result['marked'];
            $skipped = $result['skipped'];
        } else {
            CLI::write('No journal-journals.csv in ' . $dir, 'yellow');
        }

        CLI::write(sprintf(
            'Journal import: %d names (%d stored, %d persons already had one), %d journals marked as processed (%d were marked already).',
            $names,
            $stored,
            $names - $stored,
            $marked,
            $skipped
        ));

        return EXIT_SUCCESS;
    }

    /**
     * Reads a pipe separated CSV with a header row into a list of named rows.
     *
     * @return list<array<string, string>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return [];
        }

        $header = fgetcsv($handle, 0, '|');

        if ($header === false) {
            fclose($handle);

            return [];
        }

        $rows = [];

        while (($line = fgetcsv($handle, 0, '|')) !== false) {
            if ($line === [null] || $line === []) {
                continue;
            }

            $rows[] = array_combine($header, array_pad($line, count($header), ''));
        }

        fclose($handle);

        return $rows;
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
