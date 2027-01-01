<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Legal persons (the `persons` table).
 *
 * The table holds the registry data of every legal person: registered as well
 * as deregistered ones (which carry status code 10). Two derived columns,
 * `ja_pavadinimas_lc` and `adresas_norm`, are filled at import time and are
 * what the search actually matches on.
 *
 * @phpstan-type PersonRow array<string, mixed>
 */
class PersonModel extends Model
{
    /**
     * Columns returned to API clients and to the search view. The folded
     * search columns stay internal.
     */
    private const SELECT_COLUMNS = [
        'persons.ja_kodas',
        'persons.ja_pavadinimas',
        'persons.adresas',
        'persons.ja_reg_data',
        'persons.form_kodas',
        'persons.stat_kodas',
        'persons.stat_data_nuo',
        'persons.isreg_data',
        'persons.formavimo_data',
        'forms.form_pavadinimas',
        'forms.form_pav_ilgas',
        'forms.tipas',
        'statuses.stat_pavadinimas',
    ];

    protected $table            = 'persons';
    protected $primaryKey       = 'ja_kodas';
    protected $useTimestamps    = false;
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $allowedFields    = [
        'ja_kodas', 'ja_pavadinimas', 'adresas', 'ja_reg_data', 'form_kodas', 'stat_kodas',
        'stat_data_nuo', 'isreg_data', 'formavimo_data', 'ja_pavadinimas_lc', 'adresas_norm',
    ];

    /**
     * Cached result of the `individual` table lookup.
     */
    private ?bool $hasIndividualTable = null;

    /**
     * Searches persons and returns one page of results with the total count.
     *
     * @param array{
     *     ids?: list<string>,
     *     title?: list<string>,
     *     addr?: list<string>,
     *     form?: int,
     *     status?: int,
     *     reg_from?: string,
     *     reg_to?: string,
     *     unreg_from?: string,
     *     unreg_to?: string,
     *     include_deregistered?: bool,
     *     limit?: int,
     *     offset?: int,
     * } $filters
     *
     * @return array{rows: list<PersonRow>, total: int}
     */
    public function search(array $filters): array
    {
        $select = $this->selectQuery($filters);
        $count  = $this->countQuery($filters);

        $rows  = $this->db->query($select['sql'], $select['params'])->getResultArray();
        $total = (int) ($this->db->query($count['sql'], $count['params'])->getRowArray()['count'] ?? 0);

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * The SQL of the page query (used by the API debug mode).
     *
     * @param array<string, mixed> $filters
     *
     * @return array{sql: string, params: list<mixed>}
     */
    public function selectQuery(array $filters): array
    {
        [$conditions, $params] = $this->buildConditions($filters);

        $sql = 'SELECT ' . implode(', ', $this->selectColumns()) . ' FROM persons';
        $sql .= ' LEFT JOIN forms ON persons.form_kodas = forms.form_kodas';
        $sql .= ' LEFT JOIN statuses ON persons.stat_kodas = statuses.stat_kodas';

        if ($this->hasIndividualTable()) {
            $sql .= ' LEFT JOIN individual ON persons.ja_kodas = individual.ja_kodas';
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $limit  = max(1, (int) ($filters['limit'] ?? 100));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;

        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * The SQL of the count query. It scans persons only (no joins): it costs
     * about as much as the page query and does not join every matching row.
     *
     * @param array<string, mixed> $filters
     *
     * @return array{sql: string, params: list<mixed>}
     */
    public function countQuery(array $filters): array
    {
        [$conditions, $params] = $this->buildConditions($filters);
        [$sql, $countParams]   = $this->buildCountQuery($conditions, $params);

        return ['sql' => $sql, 'params' => $countParams];
    }

    /**
     * Number of active (not deregistered) persons of a legal form.
     */
    public function activeCountByForm(int $formCode): int
    {
        $row = $this->db->query(
            'SELECT COUNT(*) AS count FROM persons
             WHERE form_kodas = ? AND COALESCE(stat_kodas, 0) != ?',
            [$formCode, (int) config('Jar')->deregisteredStatusCode]
        )->getRowArray();

        return (int) ($row['count'] ?? 0);
    }

    /**
     * @return list<string>
     */
    private function selectColumns(): array
    {
        $columns = self::SELECT_COLUMNS;

        if ($this->hasIndividualTable()) {
            $columns[] = 'individual.tikr_data';
        } else {
            $columns[] = 'NULL AS tikr_data';
        }

        return $columns;
    }

    /**
     * Translates the validated search filters into SQL conditions.
     *
     * @param array<string, mixed> $filters
     *
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function buildConditions(array $filters): array
    {
        $conditions = [];
        $params     = [];

        if (($filters['reg_from'] ?? '') !== '') {
            $conditions[] = 'ja_reg_data >= ?';
            $params[]     = $filters['reg_from'];
        }

        if (($filters['reg_to'] ?? '') !== '') {
            $conditions[] = 'ja_reg_data <= ?';
            $params[]     = $filters['reg_to'];
        }

        if (($filters['unreg_from'] ?? '') !== '') {
            $conditions[] = 'isreg_data >= ?';
            $params[]     = $filters['unreg_from'];
        }

        if (($filters['unreg_to'] ?? '') !== '') {
            $conditions[] = 'isreg_data <= ?';
            $params[]     = $filters['unreg_to'];
        }

        if (($filters['ids'] ?? []) !== []) {
            $placeholders = implode(', ', array_fill(0, count($filters['ids']), '?'));
            $conditions[] = "persons.ja_kodas IN ({$placeholders})";
            foreach ($filters['ids'] as $id) {
                $params[] = $id;
            }
        }

        foreach ($filters['title'] ?? [] as $word) {
            $conditions[] = 'persons.ja_pavadinimas_lc LIKE ?';
            $params[]     = '%' . search_fold($word) . '%';
        }

        if (($filters['form'] ?? null) !== null) {
            $conditions[] = 'persons.form_kodas = ?';
            $params[]     = $filters['form'];
        }

        if (($filters['status'] ?? null) !== null) {
            $conditions[] = 'persons.stat_kodas = ?';
            $params[]     = $filters['status'];
        }

        foreach ($filters['addr'] ?? [] as $token) {
            // Whole-word match on the normalised column (stored padded with
            // spaces), so "g" does not match "Gedimino".
            $conditions[] = 'persons.adresas_norm LIKE ?';
            $params[]     = '% ' . $token . ' %';
        }

        // Deregistered persons are hidden unless explicitly requested.
        if (empty($filters['include_deregistered'])) {
            $conditions[] = 'persons.stat_kodas != ?';
            $params[]     = (int) config('Jar')->deregisteredStatusCode;
        }

        return [$conditions, $params];
    }

    /**
     * @param list<string> $conditions
     * @param list<mixed>  $params
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildCountQuery(array $conditions, array $params): array
    {
        $sql = 'SELECT COUNT(*) AS count FROM persons';
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        return [$sql, $params];
    }

    private function hasIndividualTable(): bool
    {
        return $this->hasIndividualTable ??= $this->db->tableExists('individual');
    }
}
