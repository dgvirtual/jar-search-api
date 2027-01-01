<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Classifier of legal forms (the `forms` table).
 */
class FormModel extends Model
{
    protected $table         = 'forms';
    protected $primaryKey    = 'form_kodas';
    protected $useTimestamps = false;
    protected $returnType    = 'array';
    protected $allowedFields = ['form_kodas', 'form_pavadinimas', 'form_pav_ilgas', 'tipas'];

    /**
     * All legal forms ordered by their short name (used by the API
     * `extra=forms` endpoint and by the search form).
     *
     * @return list<array<string, mixed>>
     */
    public function ordered(): array
    {
        return $this->orderBy('form_pavadinimas', 'ASC')->findAll();
    }

    /**
     * Full name of a legal form, or null when the code is unknown.
     */
    public function fullName(int $formCode): ?string
    {
        $row = $this->find($formCode);

        return $row === null ? null : (string) $row['form_pav_ilgas'];
    }

    /**
     * Map of form code => long name.
     *
     * @return array<int, string>
     */
    public function mapByLongName(): array
    {
        $map = [];
        foreach ($this->db->query('SELECT form_kodas, form_pav_ilgas FROM forms')->getResultArray() as $row) {
            $map[(int) $row['form_kodas']] = (string) $row['form_pav_ilgas'];
        }

        return $map;
    }

    /**
     * Map of long name => form code (journal parsing resolves names to codes).
     *
     * @return array<string, int>
     */
    public function mapByCode(): array
    {
        $map = [];
        foreach ($this->db->query('SELECT form_kodas, form_pav_ilgas FROM forms')->getResultArray() as $row) {
            $map[(string) $row['form_pav_ilgas']] = (int) $row['form_kodas'];
        }

        return $map;
    }
}
