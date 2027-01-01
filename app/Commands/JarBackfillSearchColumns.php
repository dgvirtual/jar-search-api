<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * One-off migration: adds the folded search columns to an existing persons
 * table and fills them.
 *
 * Replaces data/backfill-search-columns.php. Databases rebuilt by jar:init
 * already contain the columns; the command is idempotent and only rewrites
 * rows with an empty folded value.
 */
class JarBackfillSearchColumns extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:backfill-search-columns';
    protected $description = 'Adds and fills the folded search columns of the persons table.';
    protected $usage       = 'jar:backfill-search-columns';

    /**
     * Rows folded per transaction.
     */
    private const BATCH_SIZE = 5000;

    public function run(array $params)
    {
        $db = db_connect();

        if (! $db->tableExists('persons')) {
            CLI::error('The persons table does not exist in ' . \App\Libraries\DatabasePath::current());

            return EXIT_ERROR;
        }

        $columns = array_column($db->query('PRAGMA table_info(persons)')->getResultArray(), 'name');

        foreach (['ja_pavadinimas_lc', 'adresas_norm'] as $column) {
            if (! in_array($column, $columns, true)) {
                $db->query("ALTER TABLE persons ADD COLUMN {$column} TEXT");
                CLI::write("added column {$column}");
            }
        }

        foreach (['idx_persons_stat' => 'stat_kodas', 'idx_persons_form' => 'form_kodas',
            'idx_persons_ja_reg' => 'ja_reg_data', 'idx_persons_isreg' => 'isreg_data'] as $name => $column) {
            $db->query("CREATE INDEX IF NOT EXISTS {$name} ON persons({$column})");
        }

        CLI::write('indexes ensured');

        $startedAt = microtime(true);
        $updated   = 0;

        do {
            $rows = $db->query(
                'SELECT ja_kodas, ja_pavadinimas, adresas FROM persons
                 WHERE ja_pavadinimas_lc IS NULL OR adresas_norm IS NULL
                 LIMIT ' . self::BATCH_SIZE
            )->getResultArray();

            if ($rows === []) {
                break;
            }

            $db->transBegin();

            foreach ($rows as $row) {
                $db->query(
                    'UPDATE persons SET ja_pavadinimas_lc = ?, adresas_norm = ? WHERE ja_kodas = ?',
                    [
                        search_fold($row['ja_pavadinimas']) ?? '',
                        search_normalize_stored($row['adresas']),
                        $row['ja_kodas'],
                    ]
                );
            }

            $db->transCommit();

            $updated += count($rows);
            CLI::write(sprintf('folded %d rows (%.1f s)', $updated, microtime(true) - $startedAt));
        } while (true);

        $db->query('PRAGMA optimize');

        CLI::write(sprintf('done: %d rows folded in %.1f s', $updated, microtime(true) - $startedAt));

        return EXIT_SUCCESS;
    }
}
