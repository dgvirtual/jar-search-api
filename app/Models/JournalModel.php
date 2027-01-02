<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Parsed entries of the Centre of Registers information journal (`journal`).
 */
class JournalModel extends Model
{
    protected $table         = 'journal';
    protected $primaryKey    = 'id';
    protected $useTimestamps = false;
    protected $returnType    = 'array';
    protected $allowedFields = ['ja_kodas', 'ja_pavadinimas', 'content', 'section', 'journal_no', 'created_at'];

    /**
     * Creates the table when the database predates journal parsing.
     */
    public function ensureSchema(): void
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS journal (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ja_kodas INTEGER,
            ja_pavadinimas TEXT,
            content TEXT,
            section TEXT,
            journal_no TEXT,
            created_at TEXT
        )');
        $this->db->query('CREATE INDEX IF NOT EXISTS idx_journal_no ON journal(journal_no)');
    }

    /**
     * Stores parsed journal entries.
     *
     * @param list<array<string, mixed>> $entries
     */
    public function addEntries(array $entries): int
    {
        $createdAt = date('Y-m-d H:i:s');

        foreach ($entries as $entry) {
            $this->db->query(
                'INSERT INTO journal (ja_kodas, ja_pavadinimas, content, section, journal_no, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $entry['ja_kodas'],
                    $entry['ja_pavadinimas'],
                    $entry['content'],
                    $entry['section'],
                    $entry['journal_no'],
                    $createdAt,
                ]
            );
        }

        return count($entries);
    }

    /**
     * Entries stored today (the ones that still need to be turned into
     * subscriber notifications).
     *
     * @return list<array<string, mixed>>
     */
    public function entriesCreatedToday(): array
    {
        return $this->db->query(
            'SELECT * FROM journal WHERE created_at LIKE ?',
            [date('Y-m-d') . ' %']
        )->getResultArray();
    }

    /**
     * Deletes entries older than the configured retention period.
     */
    public function pruneOlderThan(int $days): int
    {
        $this->db->query(
            'DELETE FROM journal WHERE created_at < ?',
            [date('Y-m-d H:i:s', strtotime("-{$days} days"))]
        );

        return $this->db->affectedRows();
    }
}
