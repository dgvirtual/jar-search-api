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
     * The registry page of the person named the enterprise.
     */
    public const STATUS_SUCCESS = 'Success';

    /**
     * The registry page of the person had no data.
     */
    public const STATUS_NOT_FOUND = 'Not found';

    /**
     * The person is liquidated (deregistered) and its registry page had no
     * data. The registry publishes no page for a liquidated person at all, so
     * the answer is final: the row is never scraped again.
     */
    public const STATUS_NOT_FOUND_LIQUIDATED = 'Not found (liquidated)';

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
     * Persons that are not liquidated are checked before the liquidated ones:
     * the queue is long and a liquidated person most likely has no registry
     * page any more. Liquidated persons stay in the queue until they are
     * checked once, which marks them as `Not found (liquidated)`.
     *
     * @return array<string, mixed>|null the row plus a `liquidated` flag
     */
    public function nextScrapeTarget(): ?array
    {
        $hiddenCodes = $this->hiddenNameCodesPlaceholders();

        $row = $this->db->query(
            'SELECT persons.ja_kodas, individual.tikr_data, forms.form_pav_ilgas,
                    ' . $this->liquidatedFlag() . ' AS liquidated
             FROM persons
             LEFT JOIN individual ON persons.ja_kodas = individual.ja_kodas
             LEFT JOIN forms ON persons.form_kodas = forms.form_kodas
             WHERE persons.form_kodas IN (' . $hiddenCodes . ')
               AND ' . $this->targetCondition() . '
             ORDER BY liquidated ASC, tikr_data ASC
             LIMIT 1',
            array_merge([$this->deregisteredStatusCode()], $this->hiddenNameCodes())
        )->getRowArray();

        if ($row === null) {
            return null;
        }

        $row['liquidated'] = (bool) $row['liquidated'];

        return $row;
    }

    /**
     * Statistics shown by the scraper report.
     *
     * @return array{targetRecords: int, totalRecords: int, recordsToday: int, liquidatedRecords: int}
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
               AND ' . $this->targetCondition(),
            $this->hiddenNameCodes()
        )->getRowArray();

        $liquidated = $this->db->query(
            'SELECT COUNT(*) AS count FROM individual WHERE tikr_statusas = ?',
            [self::STATUS_NOT_FOUND_LIQUIDATED]
        )->getRowArray();

        return [
            'targetRecords'     => (int) ($targets['count'] ?? 0),
            'totalRecords'      => (int) ($total['count'] ?? 0),
            'recordsToday'      => (int) ($today['count'] ?? 0),
            'liquidatedRecords' => (int) ($liquidated['count'] ?? 0),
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
     * Liquidated persons whose registry page answered "no data".
     *
     * Rows written before the harvester learned to write off liquidated
     * persons look like `122319891 | NULL | Not found | 2027-01-02`: the name
     * is empty and the page had no data. The registry publishes no page for a
     * liquidated person at all, so checking such a person again can only end
     * with the same answer.
     *
     * @return list<array{ja_kodas: int|string, tikr_statusas: string, tikr_data: ?string}>
     */
    public function liquidatedNotFoundTargets(): array
    {
        return $this->db->query(
            'SELECT individual.ja_kodas, individual.tikr_statusas, individual.tikr_data
             FROM individual
             JOIN persons ON persons.ja_kodas = individual.ja_kodas
             WHERE individual.tikr_statusas = ?
               AND TRIM(COALESCE(individual.ja_pavadinimas, \'\')) = \'\'
               AND ' . $this->liquidatedFlag() . '
             ORDER BY individual.ja_kodas',
            [self::STATUS_NOT_FOUND, $this->deregisteredStatusCode()]
        )->getResultArray();
    }

    /**
     * Marks the rows of liquidatedNotFoundTargets() as `Not found (liquidated)`
     * so that the harvester does not pick them up again.
     *
     * @return int number of rows marked
     */
    public function markLiquidatedNotFoundTargets(): int
    {
        $this->db->query(
            'UPDATE individual
             SET tikr_statusas = ?
             WHERE tikr_statusas = ?
               AND TRIM(COALESCE(ja_pavadinimas, \'\')) = \'\'
               AND ja_kodas IN (
                   SELECT persons.ja_kodas FROM persons WHERE ' . $this->liquidatedFlag() . '
               )',
            [self::STATUS_NOT_FOUND_LIQUIDATED, self::STATUS_NOT_FOUND, $this->deregisteredStatusCode()]
        );

        return $this->db->affectedRows();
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
     * The file is written next to the target and renamed into place, so a
     * download that happens during the export never sees a half-written file.
     *
     * @return int number of exported rows
     */
    public function exportToCsv(string $path): int
    {
        $temporary = $path . '.tmp';

        $handle = fopen($temporary, 'w');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the CSV file for writing: ' . $temporary);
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

        if (! rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException('Could not replace the CSV file: ' . $path);
        }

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

    private function deregisteredStatusCode(): int
    {
        return (int) config('Jar')->deregisteredStatusCode;
    }

    /**
     * SQL expression that is 1 when the person is liquidated (deregistered)
     * and 0 otherwise. Takes the deregistered status code as its only bind.
     */
    private function liquidatedFlag(): string
    {
        return 'CASE WHEN COALESCE(persons.stat_kodas, 0) = ? OR persons.isreg_data IS NOT NULL THEN 1 ELSE 0 END';
    }

    /**
     * SQL condition for a person that still waits for a usable name.
     *
     * A liquidated person whose page had no data is left out: the registry has
     * no page for it any more and the answer will not change.
     */
    private function targetCondition(): string
    {
        return '(
                    individual.ja_kodas IS NULL
                    OR COALESCE(individual.tikr_statusas, \'\') != \'Success\'
                    OR TRIM(COALESCE(individual.ja_pavadinimas, \'\')) = \'\'
                    OR TRIM(individual.ja_pavadinimas) = TRIM(forms.form_pav_ilgas)
                )
                AND COALESCE(individual.tikr_statusas, \'\') != ' . $this->quote(self::STATUS_NOT_FOUND_LIQUIDATED);
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
