<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Index of the registry information journals (`journal_publications`).
 *
 * The Centre of Registers publishes one journal per day (since January 2017,
 * well over three thousand of them). The index lists every publication —
 * oid, date, number — and remembers which ones were already processed by the
 * journal backfill, which works through them from the freshest to the oldest.
 */
class JournalPublicationModel extends Model
{
    protected $table         = 'journal_publications';
    protected $primaryKey    = 'oid';
    protected $useTimestamps = false;
    protected $returnType    = 'array';
    protected $allowedFields = ['oid', 'published_on', 'number', 'processed_at', 'note'];

    /**
     * Creates the table when the database predates the journal index.
     */
    public function ensureSchema(): void
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS journal_publications (
            oid INTEGER PRIMARY KEY,
            published_on TEXT NOT NULL,
            number TEXT NOT NULL,
            processed_at TEXT,
            note TEXT
        )');
        $this->db->query(
            'CREATE INDEX IF NOT EXISTS idx_journal_publications_pending
             ON journal_publications(processed_at, published_on DESC)'
        );
    }

    /**
     * Adds the publications of one index page.
     *
     * A publication that is already in the index keeps its processed mark:
     * only the date and the number are refreshed.
     *
     * @param list<array{oid: int|string, published_on: string, number: string}> $rows
     *
     * @return int number of publications that were not in the index yet
     */
    public function addPublications(array $rows): int
    {
        $added = 0;

        foreach ($rows as $row) {
            $this->db->query(
                'INSERT OR IGNORE INTO journal_publications (oid, published_on, number) VALUES (?, ?, ?)',
                [$row['oid'], $row['published_on'], $row['number']]
            );
            $added += $this->db->affectedRows();
        }

        return $added;
    }

    /**
     * The publications that still wait to be processed, the newest first.
     *
     * @return list<array{oid: int, published_on: string, number: string, processed_at: ?string, note: ?string}>
     */
    public function pending(int $limit): array
    {
        return $this->db->query(
            'SELECT * FROM journal_publications
             WHERE processed_at IS NULL
             ORDER BY published_on DESC, oid DESC
             LIMIT ?',
            [$limit]
        )->getResultArray();
    }

    /**
     * Marks a publication as processed.
     *
     * @param string|null $note short record of what the run did with it
     */
    public function markProcessed(int $oid, ?string $note = null): void
    {
        $this->db->query(
            'UPDATE journal_publications SET processed_at = ?, note = ? WHERE oid = ?',
            [date('Y-m-d H:i:s'), $note, $oid]
        );
    }

    /**
     * Writes the processed publications to a CSV file another installation can
     * import (`jar:journal-import`).
     *
     * @return int number of rows written
     */
    public function exportProcessedToCsv(string $path): int
    {
        $handle = fopen($path, 'w');

        if ($handle === false) {
            throw new \RuntimeException('Could not open the CSV file for writing: ' . $path);
        }

        fputcsv($handle, ['oid', 'published_on', 'number', 'processed_at', 'note'], '|');

        $rows = 0;
        foreach ($this->db->query(
            'SELECT oid, published_on, number, processed_at, note
             FROM journal_publications
             WHERE processed_at IS NOT NULL
             ORDER BY published_on DESC'
        )->getResultArray() as $row) {
            fputcsv($handle, $row, '|');
            $rows++;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * Marks the publications of an exported list as processed here.
     *
     * A publication that this database has not seen yet is added to the index
     * from the row itself, so the import does not depend on the index being
     * built first.
     *
     * @param list<array<string, mixed>> $rows oid, published_on, number, processed_at, note
     *
     * @return array{marked: int, skipped: int}
     */
    public function importProcessed(array $rows): array
    {
        $marked  = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $oid      = (int) $row['oid'];
            $existing = $this->db->query(
                'SELECT processed_at FROM journal_publications WHERE oid = ?',
                [$oid]
            )->getRowArray();

            if ($existing === null) {
                $this->db->query(
                    'INSERT INTO journal_publications (oid, published_on, number, processed_at, note)
                     VALUES (?, ?, ?, ?, ?)',
                    [
                        $oid,
                        (string) $row['published_on'],
                        (string) $row['number'],
                        $row['processed_at'] ?? date('Y-m-d H:i:s'),
                        $row['note'] ?? null,
                    ]
                );
                $marked++;

                continue;
            }

            if ($existing['processed_at'] === null) {
                $this->db->query(
                    'UPDATE journal_publications SET processed_at = ?, note = ? WHERE oid = ?',
                    [$row['processed_at'] ?? date('Y-m-d H:i:s'), $row['note'] ?? null, $oid]
                );
                $marked++;

                continue;
            }

            $skipped++;
        }

        return ['marked' => $marked, 'skipped' => $skipped];
    }

    /**
     * Puts the journals that could not be read back into the queue.
     *
     * A journal is marked `not readable` when its PDF arrived but could not be
     * converted or parsed. A parser fix makes those worth another try.
     *
     * @return int number of journals re-queued
     */
    public function retryUnreadable(): int
    {
        $this->db->query(
            "UPDATE journal_publications
             SET processed_at = NULL, note = NULL
             WHERE note = 'not readable'"
        );

        return $this->db->affectedRows();
    }

    /**
     * @return array{total: int, processed: int, pending: int}
     */
    public function counts(): array
    {
        $row = $this->db->query(
            'SELECT COUNT(*) AS total,
                    SUM(CASE WHEN processed_at IS NULL THEN 0 ELSE 1 END) AS processed
             FROM journal_publications'
        )->getRowArray();

        $total     = (int) ($row['total'] ?? 0);
        $processed = (int) ($row['processed'] ?? 0);

        return [
            'total'     => $total,
            'processed' => $processed,
            'pending'   => $total - $processed,
        ];
    }
}
