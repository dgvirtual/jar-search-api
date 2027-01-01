<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Classifier of legal statuses (the `statuses` table).
 */
class StatusModel extends Model
{
    protected $table         = 'statuses';
    protected $primaryKey    = 'stat_kodas';
    protected $useTimestamps = false;
    protected $returnType    = 'array';
    protected $allowedFields = ['stat_kodas', 'stat_pavadinimas'];

    /**
     * All legal statuses ordered by name.
     *
     * @return list<array<string, mixed>>
     */
    public function ordered(): array
    {
        return $this->orderBy('stat_pavadinimas', 'ASC')->findAll();
    }

    /**
     * Map of status name => status code (journal parsing resolves names to codes).
     *
     * @return array<string, int>
     */
    public function mapByCode(): array
    {
        $map = [];
        foreach ($this->db->query('SELECT stat_kodas, stat_pavadinimas FROM statuses')->getResultArray() as $row) {
            $map[(string) $row['stat_pavadinimas']] = (int) $row['stat_kodas'];
        }

        return $map;
    }
}
