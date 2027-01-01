<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Notification subscriptions (the `subscriptions` table).
 *
 * A subscription points either at a single legal person (`subscription_type`
 * `person`, `ja_kodas`) or at a legal form (`form`, `form_kodas`).
 */
class SubscriptionModel extends Model
{
    protected $table         = 'subscriptions';
    protected $primaryKey    = 'id';
    protected $useTimestamps = false;
    protected $returnType    = 'array';
    protected $allowedFields = [
        'email', 'ja_kodas', 'form_kodas', 'subscription_type',
        'verification_id', 'verified', 'created_at',
    ];

    /**
     * Creates the table on databases that predate subscriptions.
     *
     * The legacy database has to keep working, so the schema is created (and
     * missing columns are added) at runtime instead of with a migration.
     */
    public function ensureSchema(): void
    {
        $requiredColumns = [
            'form_kodas'        => 'ALTER TABLE subscriptions ADD COLUMN form_kodas INTEGER',
            'subscription_type' => 'ALTER TABLE subscriptions ADD COLUMN subscription_type TEXT NOT NULL DEFAULT \'person\'',
            'verified'          => 'ALTER TABLE subscriptions ADD COLUMN verified INTEGER NOT NULL DEFAULT 0',
            'verification_id'   => 'ALTER TABLE subscriptions ADD COLUMN verification_id TEXT',
        ];

        if ($this->db->tableExists('subscriptions')) {
            // Fast path: an up to date table needs nothing but the indexes.
            $columns = $this->columnNames('subscriptions');
            if (array_diff_key($requiredColumns, $columns) === []) {
                $this->ensureIndexes();

                return;
            }
        } else {
            $this->db->query('CREATE TABLE IF NOT EXISTS subscriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL,
                ja_kodas INTEGER,
                form_kodas INTEGER,
                subscription_type TEXT NOT NULL DEFAULT \'person\',
                verification_id TEXT,
                verified INTEGER NOT NULL DEFAULT 0,
                created_at TEXT
            )');

            $columns = $this->columnNames('subscriptions');
        }

        foreach ($requiredColumns as $column => $sql) {
            if (! isset($columns[$column])) {
                $this->db->query($sql);
            }
        }

        $this->ensureIndexes();
    }

    /**
     * Indexes used by the subscription lookups.
     */
    private function ensureIndexes(): void
    {
        $this->db->query('CREATE INDEX IF NOT EXISTS idx_subscriptions_email ON subscriptions(email)');
        $this->db->query('CREATE INDEX IF NOT EXISTS idx_subscriptions_person ON subscriptions(ja_kodas)');
        $this->db->query('CREATE INDEX IF NOT EXISTS idx_subscriptions_form ON subscriptions(form_kodas)');
    }

    /**
     * All subscriptions of an e-mail address, with the name of the person or
     * the legal form they point at.
     *
     * @return list<array<string, mixed>>
     */
    public function forEmail(string $email): array
    {
        return $this->db->query(
            "SELECT s.*,
                    p.ja_pavadinimas AS person_name,
                    f.form_pav_ilgas AS form_name
             FROM subscriptions s
             LEFT JOIN persons p ON s.subscription_type = 'person' AND s.ja_kodas = p.ja_kodas
             LEFT JOIN forms f ON s.subscription_type = 'form' AND s.form_kodas = f.form_kodas
             WHERE s.email = ?",
            [$email]
        )->getResultArray();
    }

    /**
     * Verification ids of the confirmed subscriptions of an address.
     *
     * @return list<string>
     */
    public function verifiedVerificationIds(string $email): array
    {
        $rows = $this->db->query(
            'SELECT verification_id FROM subscriptions WHERE email = ? AND verified = 1',
            [$email]
        )->getResultArray();

        return array_column($rows, 'verification_id');
    }

    /**
     * Confirmed subscriptions of a single address, used by the notification
     * fan-out (which needs the target of every subscription).
     *
     * @return list<array<string, mixed>>
     */
    public function verifiedForEmail(string $email): array
    {
        return $this->db->query(
            'SELECT * FROM subscriptions WHERE email = ? AND verified = 1',
            [$email]
        )->getResultArray();
    }

    /**
     * Finds an unverified subscription by its verification link data.
     *
     * @return array<string, mixed>|null
     */
    public function findByVerificationId(?int $personCode, ?int $formCode, string $verificationId): ?array
    {
        if ($personCode !== null) {
            $row = $this->db->query(
                'SELECT * FROM subscriptions WHERE ja_kodas = ? AND verification_id = ?',
                [$personCode, $verificationId]
            )->getRowArray();
        } else {
            $row = $this->db->query(
                'SELECT * FROM subscriptions WHERE form_kodas = ? AND verification_id = ?',
                [$formCode, $verificationId]
            )->getRowArray();
        }

        return $row ?: null;
    }

    /**
     * Confirmed subscription of an address with the same verification id,
     * used to detect a repeated subscription request.
     *
     * @return array<string, mixed>|null
     */
    public function findDuplicate(string $email, ?int $personCode, ?int $formCode): ?array
    {
        if ($formCode !== null) {
            $row = $this->db->query(
                'SELECT * FROM subscriptions WHERE form_kodas = ? AND email = ? AND verified = 1',
                [$formCode, $email]
            )->getRowArray();
        } else {
            $row = $this->db->query(
                'SELECT * FROM subscriptions WHERE ja_kodas = ? AND email = ? AND verified = 1',
                [$personCode, $email]
            )->getRowArray();
        }

        return $row ?: null;
    }

    /**
     * Adds a pending subscription and returns its verification id.
     */
    public function create(string $email, ?int $personCode, ?int $formCode, string $verificationId): bool
    {
        $data = [
            'email'             => $email,
            'verification_id'   => $verificationId,
            'verified'          => 0,
            'created_at'        => date('Y-m-d H:i:s'),
            'subscription_type' => $formCode !== null ? 'form' : 'person',
        ];

        if ($formCode !== null) {
            $data['form_kodas'] = $formCode;
        } else {
            $data['ja_kodas'] = $personCode;
        }

        return $this->insert($data) !== false;
    }

    /**
     * Confirms a subscription; returns false when it was already confirmed.
     */
    public function confirm(int $id): bool
    {
        $this->db->query('UPDATE subscriptions SET verified = 1 WHERE id = ?', [$id]);

        return $this->db->affectedRows() > 0;
    }

    /**
     * Replaces the set of confirmed subscriptions of an address.
     *
     * @param list<int> $keepIds ids of the subscriptions to keep confirmed
     */
    public function replaceForEmail(string $email, array $keepIds): void
    {
        $subscriptions = $this->forEmail($email);

        foreach ($subscriptions as $subscription) {
            $id = (int) $subscription['id'];

            if (in_array($id, $keepIds, true)) {
                $this->db->query(
                    'UPDATE subscriptions SET verified = 1 WHERE id = ? AND email = ?',
                    [$id, $email]
                );
            } else {
                $this->db->query('DELETE FROM subscriptions WHERE id = ? AND email = ?', [$id, $email]);
            }
        }
    }

    /**
     * Number of confirmed subscriptions and number of distinct subscribers.
     *
     * @return array{subscriptions: int, subscribers: int}
     */
    public function verifiedTotals(): array
    {
        $subscriptions = $this->db->query(
            'SELECT COUNT(*) AS verified_count FROM subscriptions WHERE verified = 1'
        )->getRowArray();
        $subscribers = $this->db->query(
            'SELECT COUNT(DISTINCT email) AS subscriber_count FROM subscriptions WHERE verified = 1'
        )->getRowArray();

        return [
            'subscriptions' => (int) ($subscriptions['verified_count'] ?? 0),
            'subscribers'   => (int) ($subscribers['subscriber_count'] ?? 0),
        ];
    }

    /**
     * @return array<string, true>
     */
    private function columnNames(string $table): array
    {
        $columns = [];
        foreach ($this->db->query('PRAGMA table_info(' . $table . ')')->getResultArray() as $row) {
            $columns[(string) $row['name']] = true;
        }

        return $columns;
    }
}
