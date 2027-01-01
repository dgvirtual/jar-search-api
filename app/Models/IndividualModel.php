<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Harvested names of individual enterprises and partnerships (`individual`).
 *
 * Those legal forms do not expose their own name in the open data: the registry
 * only publishes the form name. The real name is scraped later from the
 * registry preview page and stored here, then copied into `persons`.
 */
class IndividualModel extends Model
{
    /**
     * SQL condition for rows that still need a usable name.
     */
    private const UNRESOLVED = "
        individual.tikr_statusas = 'Success'
        AND TRIM(COALESCE(individual.ja_pavadinimas, '')) != ''
        AND TRIM(individual.ja_pavadinimas) != TRIM(COALESCE(forms.form_pav_ilgas, ''))
    ";

    protected $table         = 'individual';
    protected $primaryKey    = 'ja_kodas';
    protected $useTimestamps = false;
    protected $useAutoIncrement = false;
    protected $returnType    = 'array';
    protected $allowedFields = ['ja_kodas', 'ja_pavadinimas', 'tikr_statusas', 'tikr_data'];

    /**
     * The person whose name should be scraped next (oldest attempt first).
     *
     * @return array<string, mixed>|null
     */
    public function nextScrapeTarget(): ?array
    {
        $hiddenCodes = $this->hiddenNameCodesPlaceholders();

        $row = $this->db->query(
            'SELECT persons.ja_kodas, individual.tikr_data, forms.form_pav_ilgas
             FROM persons
             LEFT JOIN individual ON persons.ja_kodas = individual.ja_kodas
             LEFT JOIN forms ON persons.form_kodas = forms.form_kodas
             WHERE persons.form_kodas IN (' . $hiddenCodes . ')
               AND (
                   individual.ja_kodas IS NULL
                   OR COALESCE(individual.tikr_statusas, \'\') != \'Success\'
                   OR TRIM(COALESCE(individual.ja_pavadinimas, \'\')) = \'\'
                   OR TRIM(individual.ja_pavadinimas) = TRIM(forms.form_pav_ilgas)
               )
             ORDER BY tikr_data ASC
             LIMIT 1',
            $this->hiddenNameCodes()
        )->getRowArray();

        return $row ?: null;
    }

    /**
     * Statistics shown by the scraper report.
     *
     * @return array{targetRecords: int, totalRecords: int, recordsToday: int}
     */
    public function counts(): array
    {
        $total = $this->db->query(
            "SELECT COUNT(*) AS count
             FROM individual
             JOIN persons ON persons.ja_kodas = individual.ja_kodas
             LEFT JOIN forms ON forms.form_kodas = persons.form_kodas
             WHERE " . self::UNRESOLVED
        )->getRowArray();

        $today = $this->db->query(
            "SELECT COUNT(*) AS count
             FROM individual
             JOIN persons ON persons.ja_kodas = individual.ja_kodas
             LEFT JOIN forms ON forms.form_kodas = persons.form_kodas
             WHERE individual.tikr_data = ? AND " . self::UNRESOLVED,
            [date('Y-m-d')]
        )->getRowArray();

        $targets = $this->db->query(
            'SELECT COUNT(*) AS count
             FROM persons
             LEFT JOIN individual ON individual.ja_kodas = persons.ja_kodas
             LEFT JOIN forms ON forms.form_kodas = persons.form_kodas
             WHERE persons.form_kodas IN (' . $this->hiddenNameCodesPlaceholders() . ')
               AND (
                   individual.ja_kodas IS NULL
                   OR COALESCE(individual.tikr_statusas, \'\') != \'Success\'
                   OR TRIM(COALESCE(individual.ja_pavadinimas, \'\')) = \'\'
                   OR TRIM(individual.ja_pavadinimas) = TRIM(forms.form_pav_ilgas)
               )',
            $this->hiddenNameCodes()
        )->getRowArray();

        return [
            'targetRecords' => (int) ($targets['count'] ?? 0),
            'totalRecords'  => (int) ($total['count'] ?? 0),
            'recordsToday'  => (int) ($today['count'] ?? 0),
        ];
    }

    /**
     * Stores the scraping result of one person.
     *
     * @param array{ja_kodas: int|string, ja_pavadinimas: ?string, tikr_statusas: string} $data
     */
    public function saveScrapeResult(array $data, bool $insert): void
    {
        if ($insert) {
            $this->db->query(
                'INSERT INTO individual (ja_pavadinimas, tikr_statusas, tikr_data, ja_kodas) VALUES (?, ?, ?, ?)',
                [$data['ja_pavadinimas'], $data['tikr_statusas'], date('Y-m-d'), $data['ja_kodas']]
            );

            return;
        }

        $this->db->query(
            'UPDATE individual SET ja_pavadinimas = ?, tikr_statusas = ?, tikr_data = ? WHERE ja_kodas = ?',
            [$data['ja_pavadinimas'], $data['tikr_statusas'], date('Y-m-d'), $data['ja_kodas']]
        );
    }

    /**
     * Copies harvested names into the persons table.
     *
     * @param bool $total when true every resolved name is copied, otherwise
     *                    only the names harvested today
     *
     * @return int number of updated persons
     */
    public function updatePersons(bool $total = false): int
    {
        $sql = 'SELECT individual.ja_kodas, individual.ja_pavadinimas
                FROM individual
                JOIN persons ON persons.ja_kodas = individual.ja_kodas
                LEFT JOIN forms ON forms.form_kodas = persons.form_kodas
                WHERE individual.tikr_statusas = \'Success\'
                  AND TRIM(COALESCE(individual.ja_pavadinimas, \'\')) != \'\'
                  AND TRIM(individual.ja_pavadinimas) != TRIM(COALESCE(forms.form_pav_ilgas, \'\'))';

        $params = [];
        if (! $total) {
            $sql .= ' AND individual.tikr_data = ?';
            $params[] = date('Y-m-d', strtotime('-1 day'));
        }

        $rows = $this->db->query($sql, $params)->getResultArray();

        $updated = 0;
        foreach ($rows as $row) {
            $this->db->query(
                'UPDATE persons SET ja_pavadinimas = ?, ja_pavadinimas_lc = ? WHERE ja_kodas = ?',
                [$row['ja_pavadinimas'], search_fold($row['ja_pavadinimas']), $row['ja_kodas']]
            );
            $updated++;
        }

        return $updated;
    }

    /**
     * Deletes harvested names of persons that changed to a legal form whose
     * name is published in the open data.
     */
    public function purgeChangedLegalForms(): int
    {
        $this->db->query(
            'DELETE FROM individual
             WHERE ja_kodas IN (
                 SELECT individual.ja_kodas
                 FROM individual
                 JOIN persons ON persons.ja_kodas = individual.ja_kodas
                 WHERE persons.form_kodas NOT IN (' . $this->hiddenNameCodesPlaceholders() . ')
             )',
            $this->hiddenNameCodes()
        );

        return $this->db->affectedRows();
    }

    /**
     * Writes the table to a pipe separated CSV file for public download.
     *
     * @return int number of exported rows
     */
    public function exportToCsv(string $path): int
    {
        if (is_file($path)) {
            unlink($path);
        }

        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the CSV file for writing: ' . $path);
        }

        fputcsv($handle, ['ja_kodas', 'ja_pavadinimas', 'tikr_statusas', 'tikr_data'], '|');

        $result = $this->db->query(
            'SELECT ja_kodas, ja_pavadinimas, tikr_statusas, tikr_data FROM individual ORDER BY tikr_data DESC'
        );

        $rows = 0;
        foreach ($result->getResultArray() as $row) {
            fputcsv($handle, $row, '|');
            $rows++;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function hiddenNameCodes(): array
    {
        return config('Jar')->codesWithHiddenNames();
    }

    private function hiddenNameCodesPlaceholders(): string
    {
        return implode(',', array_fill(0, max(1, count($this->hiddenNameCodes())), '?'));
    }
}
