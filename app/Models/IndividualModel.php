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
     * The registry document list of the person is empty ("Įrašų nerasta").
     *
     * That is only an observation: the page can be empty for many reasons —
     * the person may have been liquidated long before the registry started
     * keeping its documents, or the registry simply has no documents for it.
     * Whether the answer is final depends on the person: a liquidated person
     * with an empty document page will never get a new document, so it is not
     * asked again (see targetCondition()).
     */
    public const STATUS_DOCPAGE_EMPTY = 'docpage empty';

    /**
     * Statuses that meant the same as STATUS_DOCPAGE_EMPTY before the wording
     * settled; `jar:migrate-docpage-empty` renames them.
     */
    public const LEGACY_EMPTY_STATUSES = ['Not found', 'Not found (liquidated)'];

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
     * the queue is long and the registry has usually no documents for a
     * person that was liquidated long ago.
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
            $this->hiddenNameCodes()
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
     * `unresolvedRecords` is everyone whose name is still missing, including
     * the rows that will never be solved. `targetRecords` is the part of it
     * that is still worked on (the queue), `untriedRecords` the part of the
     * queue that has never been scraped and `docpageEmptyRecords` the part
     * that will never get a name: liquidated persons with an empty document
     * page, `docpageEmptyToday` those marked like that today.
     * `totalRecords` / `recordsToday` count the harvested names.
     *
     * @return array{unresolvedRecords: int, targetRecords: int, untriedRecords: int, docpageEmptyRecords: int, docpageEmptyToday: int, totalRecords: int, recordsToday: int}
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

        $unresolved = $this->db->query(
            'SELECT COUNT(*) AS count
             FROM persons
             LEFT JOIN individual ON individual.ja_kodas = persons.ja_kodas
             LEFT JOIN forms ON forms.form_kodas = persons.form_kodas
             WHERE persons.form_kodas IN (' . $this->hiddenNameCodesPlaceholders() . ')
               AND (
                   individual.ja_kodas IS NULL
                   OR COALESCE(individual.tikr_statusas, \'\') != ' . $this->quote(self::STATUS_SUCCESS) . '
                   OR TRIM(COALESCE(individual.ja_pavadinimas, \'\')) = \'\'
                   OR TRIM(individual.ja_pavadinimas) = TRIM(forms.form_pav_ilgas)
               )',
            $this->hiddenNameCodes()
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

        $untried = $this->db->query(
            'SELECT COUNT(*) AS count
             FROM persons
             LEFT JOIN individual ON individual.ja_kodas = persons.ja_kodas
             WHERE persons.form_kodas IN (' . $this->hiddenNameCodesPlaceholders() . ')
               AND individual.ja_kodas IS NULL',
            $this->hiddenNameCodes()
        )->getRowArray();

        $docpageEmpty = $this->db->query(
            'SELECT COUNT(*) AS count
             FROM individual
             JOIN persons ON persons.ja_kodas = individual.ja_kodas
             WHERE individual.tikr_statusas = ?
               AND ' . $this->liquidatedFlag(),
            [self::STATUS_DOCPAGE_EMPTY]
        )->getRowArray();

        $docpageEmptyToday = $this->db->query(
            'SELECT COUNT(*) AS count
             FROM individual
             JOIN persons ON persons.ja_kodas = individual.ja_kodas
             WHERE individual.tikr_statusas = ?
               AND individual.tikr_data = ?
               AND ' . $this->liquidatedFlag(),
            [self::STATUS_DOCPAGE_EMPTY, date('Y-m-d')]
        )->getRowArray();

        return [
            'unresolvedRecords'   => (int) ($unresolved['count'] ?? 0),
            'targetRecords'       => (int) ($targets['count'] ?? 0),
            'untriedRecords'      => (int) ($untried['count'] ?? 0),
            'docpageEmptyRecords' => (int) ($docpageEmpty['count'] ?? 0),
            'docpageEmptyToday'   => (int) ($docpageEmptyToday['count'] ?? 0),
            'totalRecords'        => (int) ($total['count'] ?? 0),
            'recordsToday'        => (int) ($today['count'] ?? 0),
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
     * Stores the names of individual enterprises that the registry journal
     * published for persons whose name is still missing.
     *
     * The open data carries only the legal form name for those legal forms, so
     * the name is normally scraped from the registry preview page. The journal
     * prints the real name, which saves the scrape and a proxy request. Names
     * that are already stored are left alone.
     *
     * @return int number of names stored
     */
    public function harvestJournalNames(): int
    {
        $hiddenCodes = $this->hiddenNameCodesPlaceholders();

        $rows = $this->db->query(
            'SELECT journal.ja_kodas, journal.ja_pavadinimas
             FROM journal
             JOIN persons ON persons.ja_kodas = journal.ja_kodas
             LEFT JOIN individual ON individual.ja_kodas = journal.ja_kodas
             LEFT JOIN forms ON forms.form_kodas = persons.form_kodas
             WHERE persons.form_kodas IN (' . $hiddenCodes . ')
               AND (
                   individual.ja_kodas IS NULL
                   OR COALESCE(individual.tikr_statusas, \'\') != ' . $this->quote(self::STATUS_SUCCESS) . '
                   OR TRIM(COALESCE(individual.ja_pavadinimas, \'\')) = \'\'
                   OR TRIM(individual.ja_pavadinimas) = TRIM(COALESCE(forms.form_pav_ilgas, \'\'))
               )
               AND TRIM(journal.ja_pavadinimas) != \'\'
               AND TRIM(journal.ja_pavadinimas) != TRIM(COALESCE(forms.form_pav_ilgas, \'\'))
             GROUP BY journal.ja_kodas',
            $this->hiddenNameCodes()
        )->getResultArray();

        $stored = 0;

        foreach ($rows as $row) {
            if ($this->storeJournalName((int) $row['ja_kodas'], (string) $row['ja_pavadinimas'])) {
                $stored++;
            }
        }

        return $stored;
    }

    /**
     * Stores the names of individual enterprises that the entities of one
     * parsed journal carry (JournalParser::parseRegistrations()).
     *
     * The open data has only the legal form name for those legal forms; the
     * journal entry names the enterprise itself. Only names that are still
     * missing are written, so an existing name (scraped or from the open data)
     * is never overwritten.
     *
     * @param list<array<string, mixed>> $entities  parsed journal entries
     * @param array<string, int>         $formCodes long form name => code
     *
     * @return int number of names stored
     */
    public function storeJournalEntities(array $entities, array $formCodes): int
    {
        $hidden = array_map('intval', $this->hiddenNameCodes());
        $stored = 0;

        foreach ($entities as $entity) {
            $formName = (string) ($entity['forma'] ?? '');
            $formCode = $formCodes[$formName] ?? null;
            $name     = trim((string) ($entity['ja_pavadinimas'] ?? ''));

            if ($formCode === null || ! in_array($formCode, $hidden, true)) {
                continue;
            }

            // An entry that carries only the legal form name is not a name.
            if ($name === '' || $name === $formName || $name === 'Individuali įmonė') {
                continue;
            }

            if ($this->storeJournalName((int) $entity['ja_kodas'], $name)) {
                $stored++;
            }
        }

        return $stored;
    }

    /**
     * Stores one name that the registry journal published, unless the person
     * already has a name.
     */
    public function storeJournalName(int $personCode, string $name): bool
    {
        $name = trim($name);

        if ($name === '') {
            return false;
        }

        $row = $this->db->query(
            'SELECT ja_pavadinimas, tikr_statusas FROM individual WHERE ja_kodas = ? LIMIT 1',
            [$personCode]
        )->getRowArray();

        if ($row !== null
            && $row['tikr_statusas'] === self::STATUS_SUCCESS
            && trim((string) $row['ja_pavadinimas']) !== '') {
            return false;
        }

        $this->saveScrapeResult([
            'ja_kodas'       => $personCode,
            'ja_pavadinimas' => $name,
            'tikr_statusas'  => self::STATUS_SUCCESS,
        ], $row === null);

        return true;
    }

    /**
     * Writes the harvested names to a CSV file another installation can import
     * (`jar:journal-import`).
     *
     * @return int number of rows written
     */
    public function exportNamesToCsv(string $path): int
    {
        $handle = fopen($path, 'w');

        if ($handle === false) {
            throw new \RuntimeException('Could not open the CSV file for writing: ' . $path);
        }

        fputcsv($handle, ['ja_kodas', 'ja_pavadinimas', 'tikr_statusas', 'tikr_data'], '|');

        $rows = 0;
        foreach ($this->db->query(
            'SELECT ja_kodas, ja_pavadinimas, tikr_statusas, tikr_data
             FROM individual
             WHERE tikr_statusas = ?
             ORDER BY ja_kodas',
            [self::STATUS_SUCCESS]
        )->getResultArray() as $row) {
            fputcsv($handle, $row, '|');
            $rows++;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * Rows that still carry one of the LEGACY_EMPTY_STATUSES wordings.
     *
     * They say the same thing as STATUS_DOCPAGE_EMPTY: the registry document
     * list of the person was empty, for example
     * `122319891 | NULL | Not found | 2027-01-02`. Whether such a row is
     * checked again is decided by targetCondition() (liquidated persons with
     * an empty document page are not), so the rename only settles the wording.
     *
     * @return list<array{ja_kodas: int|string, ja_pavadinimas: ?string, tikr_statusas: string, tikr_data: ?string}>
     */
    public function legacyEmptyStatusRows(): array
    {
        return $this->db->query(
            'SELECT ja_kodas, ja_pavadinimas, tikr_statusas, tikr_data
             FROM individual
             WHERE tikr_statusas IN (' . $this->placeholders(self::LEGACY_EMPTY_STATUSES) . ')
             ORDER BY ja_kodas',
            self::LEGACY_EMPTY_STATUSES
        )->getResultArray();
    }

    /**
     * Renames the rows of legacyEmptyStatusRows() to `docpage empty`.
     *
     * @return int number of renamed rows
     */
    public function migrateLegacyEmptyStatuses(): int
    {
        $this->db->query(
            'UPDATE individual
             SET tikr_statusas = ?
             WHERE tikr_statusas IN (' . $this->placeholders(self::LEGACY_EMPTY_STATUSES) . ')',
            array_merge([self::STATUS_DOCPAGE_EMPTY], self::LEGACY_EMPTY_STATUSES)
        );

        return $this->db->affectedRows();
    }

    /**
     * Copies harvested names into the persons table.
     *
     * @param bool $total when true every resolved name is copied, otherwise
     *                    only the names harvested today     *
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
     * and 0 otherwise. The status code is an integer from the configuration,
     * so it is inlined instead of bound: the expression is used in several
     * places of the same query and the bind order would become fragile.
     */
    private function liquidatedFlag(): string
    {
        return 'CASE WHEN COALESCE(persons.stat_kodas, 0) = ' . $this->deregisteredStatusCode()
            . ' OR persons.isreg_data IS NOT NULL THEN 1 ELSE 0 END';
    }

    /**
     * SQL condition for a person that still waits for a usable name.
     *
     * A liquidated person whose document page is empty is left out: the
     * registry will never add a document for it, so asking again cannot
     * change the answer. The same empty page of an active person keeps it in
     * the queue — the registry may still publish something there.
     */
    private function targetCondition(): string
    {
        return '(
                    individual.ja_kodas IS NULL
                    OR COALESCE(individual.tikr_statusas, \'\') != ' . $this->quote(self::STATUS_SUCCESS) . '
                    OR TRIM(COALESCE(individual.ja_pavadinimas, \'\')) = \'\'
                    OR TRIM(individual.ja_pavadinimas) = TRIM(forms.form_pav_ilgas)
                )
                AND NOT (
                    COALESCE(individual.tikr_statusas, \'\') = ' . $this->quote(self::STATUS_DOCPAGE_EMPTY) . '
                    AND ' . $this->liquidatedFlag() . ' = 1
                )';
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * @param list<string> $values
     */
    private function placeholders(array $values): string
    {
        return implode(',', array_fill(0, max(1, count($values)), '?'));
    }
}
