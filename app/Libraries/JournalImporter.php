<?php

namespace App\Libraries;

use App\Models\FormModel;
use App\Models\JournalModel;
use App\Models\SettingModel;
use App\Models\StatusModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Applies a parsed information journal to the database.
 */
class JournalImporter
{
    /**
     * @var array<string, int> legal form name => code
     */
    private array $formCodes;

    /**
     * @var array<string, int> legal status name => code
     */
    private array $statusCodes;

    public function __construct(private readonly BaseConnection $db)
    {
        $this->formCodes   = (new FormModel())->mapByCode();
        $this->statusCodes = (new StatusModel())->mapByCode();
    }

    /**
     * Applies the registration/deregistration part of the journal to the
     * persons table.
     *
     * @param list<array<string, mixed>> $entities
     *
     * @return array{
     *     registered: list<array<string, mixed>>,
     *     unregistered: list<array<string, mixed>>,
     *     updated: list<array<string, mixed>>,
     *     defective: list<array<string, mixed>>,
     *     total: int
     * }
     */
    public function applyRegistrations(array $entities): array
    {
        $result = [
            'registered'   => [],
            'unregistered' => [],
            'updated'      => [],
            'defective'    => [],
            'total'        => count($entities),
        ];

        foreach ($entities as $entity) {
            if (! isset($this->formCodes[$entity['forma'] ?? ''], $this->statusCodes[$entity['statusas'] ?? ''])) {
                $entity['problem'] = 'missing form or status';
                $result['defective'][] = $entity;

                continue;
            }

            $row = $this->db->query(
                'SELECT * FROM persons WHERE ja_kodas = ? LIMIT 1',
                [$entity['ja_kodas']]
            )->getRowArray();

            $case = $this->caseFor($entity, $row);

            if ($case === 'register') {
                $result['registered'][] = $this->insertPerson($entity);
            } elseif ($case === 'exists') {
                $entity['problem'] = 'entry exists but was marked for registration';
                $result['defective'][] = $entity;
            } elseif ($this->updatePerson($entity, $case)) {
                $result[$case === 'update' ? 'updated' : 'unregistered'][] = $entity;
            } else {
                $entity['problem'] = 'Database inserting problem';
                $result['defective'][] = $entity;
            }
        }

        return $result;
    }

    /**
     * Stores the public notification part of the journal and queues the
     * subscriber notifications for it.
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return int number of queued notifications
     */
    public function saveNotifications(array $entries, NotificationService $notifications, JournalModel $journal): int
    {
        $journal->addEntries($entries);

        return $notifications->queueJournalNotifications($journal->entriesCreatedToday());
    }

    /**
     * Which kind of change an entry describes.
     *
     * @param array<string, mixed>      $entity
     * @param array<string, mixed>|null $row
     */
    private function caseFor(array $entity, ?array $row): string
    {
        if (isset($entity['pakeit_data'])) {
            return 'update';
        }

        if (isset($entity['isreg_data'])) {
            return 'unregister';
        }

        return $row === null ? 'register' : 'exists';
    }

    /**
     * Inserts a newly registered person.
     *
     * @param array<string, mixed> $entity
     *
     * @return array<string, mixed>
     */
    private function insertPerson(array $entity): array
    {
        $this->db->query(
            'INSERT INTO persons
                (ja_kodas, ja_pavadinimas, adresas, form_kodas, stat_kodas, stat_data_nuo, ja_reg_data,
                 formavimo_data, ja_pavadinimas_lc, adresas_norm)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $entity['ja_kodas'],
                $entity['ja_pavadinimas'],
                $entity['adresas'] ?? null,
                $this->formCodes[$entity['forma']],
                $this->statusCodes[$entity['statusas']],
                $entity['ja_reg_data'] ?? null,
                $entity['ja_reg_data'] ?? null,
                $entity['ja_reg_data'] ?? null,
                search_fold($entity['ja_pavadinimas']),
                search_normalize_stored($entity['adresas'] ?? null),
            ]
        );

        return $entity;
    }

    /**
     * Updates an existing person with the change and/or deregistration data.
     *
     * @param array<string, mixed> $entity
     */
    private function updatePerson(array $entity, string $case): bool
    {
        $statCode = $this->statusCodes[$entity['statusas']];
        $previous = $this->db->query('SELECT stat_kodas FROM persons WHERE ja_kodas = ?', [$entity['ja_kodas']])->getRowArray();

        $fields = [];

        if ($case === 'update') {
            $fields['form_kodas']      = $this->formCodes[$entity['forma']];
            $fields['stat_kodas']      = $statCode;
            $fields['formavimo_data']  = $entity['pakeit_data'];
            if ((int) ($previous['stat_kodas'] ?? 0) !== $statCode) {
                $fields['stat_data_nuo'] = $entity['pakeit_data'];
            }
        } else {
            $fields['stat_kodas']     = $statCode;
            $fields['stat_data_nuo']  = $entity['isreg_data'];
            $fields['formavimo_data'] = $entity['isreg_data'];
            $fields['isreg_data']     = $entity['isreg_data'];
        }

        if (! empty($entity['ja_pavadinimas'])) {
            $fields['ja_pavadinimas']    = $entity['ja_pavadinimas'];
            $fields['ja_pavadinimas_lc'] = search_fold($entity['ja_pavadinimas']);
        }

        if (! empty($entity['adresas'])) {
            $fields['adresas']      = $entity['adresas'];
            $fields['adresas_norm'] = search_normalize_stored($entity['adresas']);
        }

        $assignments = [];
        $params      = [];
        foreach ($fields as $column => $value) {
            $assignments[] = $column . ' = ?';
            $params[]      = $value;
        }

        if ($assignments === []) {
            return true;
        }

        $params[] = $entity['ja_kodas'];

        return $this->db->query(
            'UPDATE persons SET ' . implode(', ', $assignments) . ' WHERE ja_kodas = ?',
            $params
        ) !== false;
    }
}
