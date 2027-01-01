<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/**
 * Downloads open data CSV files of the Centre of Registers and loads them
 * into the `persons`, `forms`, `statuses` and `individual` tables.
 *
 * The CSV files are pipe separated and arrive with a header line that is used
 * to verify that the file format is still the one the importer expects.
 */
class CsvImporter
{
    /**
     * Rows inserted per transaction.
     */
    private const BATCH_SIZE = 500;

    /**
     * Expected header lines per file type.
     */
    private const EXPECTED_HEADERS = [
        "ja_kodas|ja_pavadinimas|adresas|ja_reg_data|form_kodas|form_pavadinimas|stat_kodas|stat_pavadinimas|stat_data_nuo|formavimo_data\n",
        "ja_kodas|ja_pavadinimas|adresas|ja_reg_data|form_kodas|form_pavadinimas|isreg_data|formavimo_data\n",
        "stat_kodas|stat_pavadinimas|stat_name|formavimo_data\n",
        "form_kodas|form_pavadinimas|form_pav_ilgas|form_name|tipas|type|formavimo_data\n",
        "ja_kodas|ja_pavadinimas|tikr_statusas|tikr_data\n",
    ];

    /**
     * DDL of every table, run on a fresh import.
     */
    private const CREATE_SQL = [
        'forms' => [
            'CREATE TABLE IF NOT EXISTS forms (
                form_kodas INTEGER PRIMARY KEY,
                form_pavadinimas TEXT COLLATE utf8_lithuanian_ci,
                form_pav_ilgas TEXT COLLATE utf8_lithuanian_ci,
                tipas TEXT
            )',
            'CREATE INDEX idx_form_pavadinimas ON forms(form_pavadinimas COLLATE utf8_lithuanian_ci)',
            'CREATE INDEX idx_form_pav_ilgas ON forms(form_pav_ilgas COLLATE utf8_lithuanian_ci)',
            'CREATE INDEX idx_form_tipas ON forms(tipas)',
        ],
        'statuses' => [
            'CREATE TABLE IF NOT EXISTS statuses (
                stat_kodas INTEGER PRIMARY KEY,
                stat_pavadinimas TEXT COLLATE utf8_lithuanian_ci
            )',
            'CREATE INDEX idx_stat_pavadinimas ON statuses(stat_pavadinimas COLLATE utf8_lithuanian_ci)',
        ],
        'persons' => [
            'CREATE TABLE IF NOT EXISTS persons (
                ja_kodas INTEGER PRIMARY KEY,
                ja_pavadinimas TEXT COLLATE utf8_lithuanian_ci,
                adresas TEXT COLLATE utf8_lithuanian_ci,
                ja_reg_data TEXT,
                form_kodas INTEGER,
                stat_kodas INTEGER,
                stat_data_nuo TEXT,
                isreg_data TEXT,
                formavimo_data TEXT,
                ja_pavadinimas_lc TEXT,
                adresas_norm TEXT
            )',
            'CREATE INDEX idx_ja_pavadinimas ON persons(ja_pavadinimas COLLATE utf8_lithuanian_ci)',
            'CREATE INDEX idx_adresas ON persons(adresas COLLATE utf8_lithuanian_ci)',
            // filters used by the API: status, legal form and registration dates
            'CREATE INDEX idx_persons_stat ON persons(stat_kodas)',
            'CREATE INDEX idx_persons_form ON persons(form_kodas)',
            'CREATE INDEX idx_persons_ja_reg ON persons(ja_reg_data)',
            'CREATE INDEX idx_persons_isreg ON persons(isreg_data)',
        ],
        'individual' => [
            'CREATE TABLE IF NOT EXISTS individual (
                ja_kodas INTEGER PRIMARY KEY,
                ja_pavadinimas TEXT COLLATE utf8_lithuanian_ci,
                tikr_statusas TEXT,
                tikr_data TEXT
            )',
        ],
    ];

    /**
     * @param string $table        persons|forms|statuses|individual
     * @param bool   $unregistered load the deregistered persons file into the
     *                             persons table as well
     */
    public function __construct(
        private readonly BaseConnection $db,
        private readonly string $table,
        private readonly bool $unregistered = false
    ) {
        if (! isset(self::CREATE_SQL[$table])) {
            throw new RuntimeException('Unknown table to import: ' . $table);
        }
    }

    /**
     * Local path of the CSV file of this import.
     */
    public function path(): string
    {
        return WRITEPATH . $this->table . ($this->unregistered ? 'Unreg' : '') . '.csv';
    }

    /**
     * Downloads the CSV file when it is not present yet.
     *
     * @param bool $delete remove a previously downloaded file first
     */
    public function download(bool $delete = true): bool
    {
        $path = $this->path();

        if ($delete && is_file($path)) {
            unlink($path);
        }

        if (is_file($path)) {
            return true;
        }

        $source = fopen(config('Jar')->openDataUrl($this->table, $this->unregistered), 'r');
        if ($source === false) {
            return false;
        }

        file_put_contents($path, $source);
        fclose($source);

        return is_file($path);
    }

    /**
     * Reads the data snapshot date (`formavimo_data`) of the downloaded file.
     *
     * Returns null when the file is missing or its header is not the expected
     * one, which means the registry changed the format.
     */
    public function dateInFile(): ?string
    {
        $handle = fopen($this->path(), 'r');
        if ($handle === false) {
            return null;
        }

        $header = fgets($handle);
        $date   = null;

        if (in_array($header, self::EXPECTED_HEADERS, true)) {
            $fields = str_getcsv((string) fgets($handle), '|');
            $date   = $fields[count($fields) - 1] ?? null;
        }

        fclose($handle);

        return $date;
    }

    /**
     * Drops and recreates the target table.
     *
     * The deregistered persons are loaded into the same `persons` table, so
     * that table is only dropped for the registered persons file.
     */
    public function refreshTable(): bool
    {
        if ($this->unregistered) {
            return true;
        }

        $this->db->query('DROP TABLE IF EXISTS ' . $this->table);

        foreach (self::CREATE_SQL[$this->table] as $statement) {
            if ($this->db->query($statement) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Loads the downloaded CSV file into the table.
     *
     * @return array{success: bool, message: string, rows_inserted?: int}
     */
    public function fillTable(): array
    {
        $handle = fopen($this->path(), 'r');
        if ($handle === false) {
            return ['success' => false, 'message' => 'Error opening CSV file'];
        }

        fgets($handle); // header

        $write = 'write' . ucfirst($this->table) . ($this->unregistered ? 'Unreg' : '');

        try {
            $rows     = [];
            $inserted = 0;

            while (($data = fgetcsv($handle, 0, '|')) !== false) {
                $rows[] = $data;

                if (count($rows) >= self::BATCH_SIZE) {
                    $inserted += $this->{$write}($rows);
                    $rows = [];
                }
            }

            if ($rows !== []) {
                $inserted += $this->{$write}($rows);
            }
        } finally {
            fclose($handle);
        }

        // Let SQLite refresh its planner statistics after a bulk load.
        $this->db->query('PRAGMA optimize');

        return [
            'success'       => true,
            'message'       => 'Table filled successfully',
            'rows_inserted' => $inserted,
        ];
    }

    /**
     * Registered persons.
     *
     * ja_kodas|ja_pavadinimas|adresas|ja_reg_data|form_kodas|form_pavadinimas|
     * stat_kodas|stat_pavadinimas|stat_data_nuo|formavimo_data
     *
     * @param list<list<string>> $rows
     */
    private function writePersons(array $rows): int
    {
        $query = $this->db->prepare(
            'INSERT INTO persons
             (ja_kodas, ja_pavadinimas, adresas, ja_reg_data, form_kodas, stat_kodas, stat_data_nuo,
              formavimo_data, ja_pavadinimas_lc, adresas_norm)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $this->db->transBegin();

        try {
            foreach ($rows as $data) {
                $query->execute(
                    (int) $data[0],
                    $data[1],
                    $data[2],
                    $data[3],
                    (int) $data[4],
                    (int) $data[6],
                    $data[8],
                    $data[9],
                    search_fold($data[1]),
                    search_normalize_stored($data[2])
                );
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return count($rows);
    }

    /**
     * Deregistered persons (they are stored with the deregistered status).
     *
     * ja_kodas|ja_pavadinimas|adresas|ja_reg_data|form_kodas|form_pavadinimas|
     * isreg_data|formavimo_data
     *
     * @param list<list<string>> $rows
     */
    private function writePersonsUnreg(array $rows): int
    {
        $query = $this->db->prepare(
            'INSERT INTO persons
             (ja_kodas, ja_pavadinimas, adresas, ja_reg_data, form_kodas, isreg_data, formavimo_data,
              stat_kodas, stat_data_nuo, ja_pavadinimas_lc, adresas_norm)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $deregistered = (int) config('Jar')->deregisteredStatusCode;

        $this->db->transBegin();

        try {
            foreach ($rows as $data) {
                $query->execute(
                    (int) $data[0],
                    $data[1],
                    $data[2],
                    $data[3],
                    (int) $data[4],
                    $data[6],
                    $data[7],
                    $deregistered,
                    $data[6],
                    search_fold($data[1]),
                    search_normalize_stored($data[2])
                );
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return count($rows);
    }

    /**
     * Legal forms: form_kodas|form_pavadinimas|form_pav_ilgas|form_name|tipas|...
     *
     * @param list<list<string>> $rows
     */
    private function writeForms(array $rows): int
    {
        $query = $this->db->prepare(
            'INSERT INTO forms (form_kodas, form_pavadinimas, form_pav_ilgas, tipas) VALUES (?, ?, ?, ?)'
        );

        $this->db->transBegin();

        try {
            foreach ($rows as $data) {
                $query->execute((int) $data[0], $data[1], $data[2], $data[4]);
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return count($rows);
    }

    /**
     * Legal statuses: stat_kodas|stat_pavadinimas|stat_name|formavimo_data
     *
     * @param list<list<string>> $rows
     */
    private function writeStatuses(array $rows): int
    {
        $query = $this->db->prepare('INSERT INTO statuses (stat_kodas, stat_pavadinimas) VALUES (?, ?)');

        $this->db->transBegin();

        try {
            foreach ($rows as $data) {
                $query->execute((int) $data[0], $data[1]);
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return count($rows);
    }

    /**
     * Harvested individual enterprise names.
     *
     * @param list<list<string>> $rows
     */
    private function writeIndividual(array $rows): int
    {
        $query = $this->db->prepare(
            'INSERT INTO individual (ja_kodas, ja_pavadinimas, tikr_statusas, tikr_data) VALUES (?, ?, ?, ?)'
        );

        $this->db->transBegin();

        try {
            foreach ($rows as $data) {
                $query->execute((int) $data[0], $data[1], $data[2], $data[3]);
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return count($rows);
    }
}
