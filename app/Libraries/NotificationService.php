<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Queueing and delivery of subscriber notifications.
 *
 * Journal entries are turned into notification rows which are then delivered
 * by a separate sender run. Two kinds of recipients exist:
 *
 *  - person subscriptions: one message per matching person and journal;
 *  - legal form subscriptions: one digest per journal, so a busy form does not
 *    flood a mailbox.
 *
 * A recipient gets at most `subscriptionEmailDailyLimit` separate person alerts
 * per day; the rest is collected into an overflow digest that is available the
 * next day.
 */
class NotificationService
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Creates/updates the notifications table on legacy databases.
     */
    public function ensureSchema(): void
    {
        $this->exec("CREATE TABLE IF NOT EXISTS notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT,
            person TEXT,
            subject TEXT,
            content TEXT,
            sent_at TEXT,
            created_at TEXT,
            journal_no TEXT,
            notification_type TEXT,
            queue_key TEXT,
            digest_id INTEGER,
            available_at TEXT
        )");

        $columns = [];
        foreach ($this->db->query('PRAGMA table_info(notifications)')->getResultArray() as $row) {
            $columns[(string) $row['name']] = true;
        }

        $missing = [
            'journal_no'        => 'TEXT',
            'notification_type' => 'TEXT',
            'queue_key'         => 'TEXT',
            'digest_id'         => 'INTEGER',
            'available_at'      => 'TEXT',
        ];

        foreach ($missing as $column => $type) {
            if (! isset($columns[$column])) {
                $this->exec("ALTER TABLE notifications ADD COLUMN {$column} {$type}");
            }
        }

        // Rows written before notification types existed are legacy form alerts.
        $this->exec("UPDATE notifications
            SET notification_type = CASE WHEN person IS NULL THEN 'legacy_form' ELSE 'person' END
            WHERE notification_type IS NULL OR notification_type = ''");

        $this->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_notifications_queue_key ON notifications(queue_key)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_notifications_pending ON notifications(sent_at, available_at, digest_id, id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_notifications_email_type_sent ON notifications(email, notification_type, sent_at)');

        // Fill in the journal number of the old form notifications, so they can
        // be grouped per journal like the new ones.
        $legacy = $this->db->query("SELECT id, content FROM notifications
            WHERE notification_type = 'legacy_form' AND journal_no IS NULL AND sent_at IS NULL")->getResultArray();

        foreach ($legacy as $row) {
            $this->db->query(
                'UPDATE notifications SET journal_no = ? WHERE id = ?',
                [$this->extractJournalNumber((string) $row['content']) ?? '', (int) $row['id']]
            );
        }
    }

    /**
     * Extracts the journal number from the content of a legacy notification.
     */
    public function extractJournalNumber(string $content): ?string
    {
        $plainText = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (preg_match('/RC informacinių pranešimų žurnalo numeris:\s*([^\s<]+)/u', $plainText, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Turns today's journal entries into queued notifications.
     *
     * @param list<array<string, mixed>> $journalEntries
     *
     * @return int number of newly queued notifications
     */
    public function queueJournalNotifications(array $journalEntries): int
    {
        $personNotifications = [];
        $formDigests         = [];

        $subscriptionSql = 'SELECT email, subscription_type
            FROM subscriptions
            WHERE verified = 1
              AND (
                  (subscription_type = \'person\' AND ja_kodas = ?)
                  OR
                  (subscription_type = \'form\' AND form_kodas = (
                      SELECT form_kodas FROM persons WHERE ja_kodas = ?
                  ))
              )';

        foreach ($journalEntries as $entry) {
            $personCode = (int) $entry['ja_kodas'];
            $journalNo  = (string) ($entry['journal_no'] ?? '');

            $eventKey = hash('sha256', $journalNo . "\0" . $personCode . "\0"
                . (string) $entry['ja_pavadinimas'] . "\0" . (string) $entry['section'] . "\0" . (string) $entry['content']);

            $name         = htmlspecialchars((string) $entry['ja_pavadinimas'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $journalNoHtml = htmlspecialchars($journalNo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $eventContent = '<article><h3>' . $name . '</h3><div>' . trim((string) $entry['content']) . '</div>'
                . '<p>RC informacinių pranešimų žurnalo numeris: ' . $journalNoHtml
                . '<br>Žurnalo sekcija: <strong>' . htmlspecialchars((string) $entry['section'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>'
                . '<br><a href="' . config('Jar')->registryUrl(config('Jar')->journalListPath) . '">RC žurnalų puslapis</a></p></article>';

            $directRecipients = [];
            $formRecipients   = [];

            foreach ($this->db->query($subscriptionSql, [$personCode, $personCode])->getResultArray() as $subscription) {
                $email = trim((string) $subscription['email']);
                if ($email === '') {
                    continue;
                }

                $emailKey = strtolower($email);
                if ($subscription['subscription_type'] === 'person') {
                    $directRecipients[$emailKey] = $email;
                } elseif ($subscription['subscription_type'] === 'form') {
                    $formRecipients[$emailKey] = $email;
                }
            }

            foreach ($directRecipients as $email) {
                $personNotifications[] = [
                    'email'         => $email,
                    'person'        => $personCode,
                    'subject'       => 'Naujas pranešimas apie juridinį asmenį ' . $entry['ja_pavadinimas'],
                    'content'       => $eventContent,
                    'journal_no'    => $journalNo,
                    'queue_key'     => $this->queueKey('person', $email, $journalNo . "\0" . $eventKey),
                ];
            }

            foreach ($formRecipients as $emailKey => $email) {
                // A person subscription already delivers this event.
                if (isset($directRecipients[$emailKey])) {
                    continue;
                }

                $groupKey = $emailKey . "\0" . $journalNo;
                $formDigests[$groupKey] ??= [
                    'email'      => $email,
                    'journal_no' => $journalNo,
                    'events'     => [],
                ];
                $formDigests[$groupKey]['events'][$eventKey] = $eventContent;
            }
        }

        $createdAt = date('Y-m-d H:i:s');
        $queued    = 0;

        foreach ($personNotifications as $notification) {
            $queued += (int) $this->enqueue($notification + [
                'created_at'        => $createdAt,
                'notification_type' => 'person',
                'available_at'      => null,
            ]);
        }

        foreach ($formDigests as $digest) {
            $journalNo = $digest['journal_no'];
            $queued += (int) $this->enqueue([
                'email'             => $digest['email'],
                'person'            => null,
                'subject'           => 'Nauji pranešimai pagal teisinę formą – RC žurnalas ' . $journalNo,
                'content'           => '<p>Šiame Registrų centro informaciniame žurnale rasta ' . count($digest['events'])
                    . ' pranešimų apie prenumeruojamos teisinės formos juridinius asmenis.</p>'
                    . implode("\n", $digest['events']),
                'created_at'        => $createdAt,
                'journal_no'        => $journalNo,
                'notification_type' => 'form_digest',
                'queue_key'         => $this->queueKey('form', $digest['email'], $journalNo),
                'available_at'      => null,
            ]);
        }

        return $queued;
    }

    /**
     * Sends one batch of pending notifications.
     *
     * @param callable(string, string, string): bool $sendEmail
     *
     * @return array{sent: int, failed: int, attempted: int}
     */
    public function sendPendingBatch(callable $sendEmail, int $batchLimit, int $dailyLimit, ?string $now = null): array
    {
        if ($batchLimit < 1 || $dailyLimit < 1) {
            throw new InvalidArgumentException('Email batch and daily limits must be positive.');
        }

        $now       = $now ?? date('Y-m-d H:i:s');
        $today     = substr($now, 0, 10);
        $tomorrow  = date('Y-m-d', strtotime($today . ' +1 day'));
        $excluded  = [];
        $sent      = 0;
        $failed    = 0;
        $attempted = 0;

        while ($attempted < $batchLimit) {
            $notification = $this->nextPending($now, $excluded);
            if ($notification === null) {
                break;
            }

            $type = $notification['notification_type']
                ?: ($notification['person'] === null ? 'legacy_form' : 'person');

            if ($type === 'legacy_form') {
                $digestId     = $this->prepareLegacyFormDigest($notification, $now);
                $notification = $this->rowById($digestId);
            } elseif ($type === 'person') {
                $sentToday = (int) ($this->db->query(
                    "SELECT COUNT(*) AS count FROM notifications
                     WHERE email = ? AND notification_type = 'person'
                       AND sent_at >= ? AND sent_at < ? AND digest_id IS NULL",
                    [$notification['email'], $today . ' 00:00:00', $tomorrow . ' 00:00:00']
                )->getRowArray()['count'] ?? 0);

                if ($sentToday >= $dailyLimit) {
                    $digestId = $this->prepareOverflowDigest(
                        (string) $notification['email'],
                        $today,
                        $tomorrow,
                        $now,
                        $dailyLimit
                    );
                    $digest = $this->rowById($digestId);

                    // The overflow digest is only available the next day: leave
                    // the alert queued and stop blocking the batch with it.
                    if ($digest['available_at'] !== null && $digest['available_at'] > $now) {
                        $excluded[] = (int) $notification['id'];

                        continue;
                    }

                    $notification = $digest;
                }
            }

            $attempted++;

            if (! $sendEmail((string) $notification['email'], (string) $notification['subject'], (string) $notification['content'])) {
                $failed++;
                $excluded[] = (int) $notification['id'];

                continue;
            }

            $this->markSent((int) $notification['id'], $now);
            $sent++;
        }

        return ['sent' => $sent, 'failed' => $failed, 'attempted' => $attempted];
    }

    /**
     * Deletes sent notifications older than the configured retention period.
     */
    public function prune(int $days): int
    {
        $this->db->query(
            'DELETE FROM notifications WHERE sent_at IS NOT NULL AND sent_at < ?',
            [date('Y-m-d H:i:s', strtotime("-{$days} days"))]
        );

        return $this->db->affectedRows();
    }

    /**
     * Unique key of a queued notification: one message per recipient and event.
     */
    public function queueKey(string $type, string $email, string $key): string
    {
        return $type . ':' . hash('sha256', strtolower(trim($email)) . "\0" . $key);
    }

    /**
     * Queues a notification; returns false when it was already queued.
     *
     * @param array<string, mixed> $notification
     */
    private function enqueue(array $notification): bool
    {
        $this->db->query(
            'INSERT OR IGNORE INTO notifications
                (email, person, subject, content, created_at, journal_no, notification_type, queue_key, available_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $notification['email'],
                $notification['person'] ?? null,
                $notification['subject'],
                $notification['content'],
                $notification['created_at'],
                $notification['journal_no'] ?? null,
                $notification['notification_type'],
                $notification['queue_key'],
                $notification['available_at'] ?? null,
            ]
        );

        return $this->db->affectedRows() === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nextPending(string $now, array $excludedIds): ?array
    {
        $sql    = 'SELECT * FROM notifications
                   WHERE sent_at IS NULL AND digest_id IS NULL
                     AND (available_at IS NULL OR available_at <= ?)';
        $params = [$now];

        foreach (array_values($excludedIds) as $id) {
            $sql .= ' AND id != ?';
            $params[] = (int) $id;
        }

        $sql .= ' ORDER BY id LIMIT 1';

        return $this->db->query($sql, $params)->getRowArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function rowById(int $id): array
    {
        $row = $this->db->query('SELECT * FROM notifications WHERE id = ?', [$id])->getRowArray();

        if ($row === null) {
            throw new RuntimeException('Notification ' . $id . ' does not exist.');
        }

        return $row;
    }

    /**
     * Collects the notifications that exceed the daily limit into a digest.
     */
    private function prepareOverflowDigest(string $email, string $today, string $tomorrow, string $now, int $dailyLimit): int
    {
        $sentToday = $this->db->query(
            "SELECT id FROM notifications
             WHERE email = ? AND notification_type = 'overflow_digest'
               AND sent_at >= ? AND sent_at < ? LIMIT 1",
            [$email, $today . ' 00:00:00', $tomorrow . ' 00:00:00']
        )->getRowArray();

        $digestDate  = $sentToday === null ? $today : $tomorrow;
        $availableAt = $digestDate . ' 00:00:00';

        $digestId = $this->createDigest([
            'email'             => $email,
            'subject'           => 'Dienos juridinių asmenų pranešimų suvestinė',
            'journal_no'        => null,
            'notification_type' => 'overflow_digest',
            'queue_key'         => $this->queueKey('overflow', $email, $digestDate),
            'available_at'      => $availableAt,
        ], $now);

        // A digest of today that has already been sent must not be reused.
        if ($this->rowById($digestId)['sent_at'] !== null) {
            $digestDate  = $tomorrow;
            $availableAt = $digestDate . ' 00:00:00';

            $digestId = $this->createDigest([
                'email'             => $email,
                'subject'           => 'Dienos juridinių asmenų pranešimų suvestinė',
                'journal_no'        => null,
                'notification_type' => 'overflow_digest',
                'queue_key'         => $this->queueKey('overflow', $email, $digestDate . ':' . $now),
                'available_at'      => $availableAt,
            ], $now);
        }

        $this->db->query(
            "UPDATE notifications SET digest_id = ?
             WHERE email = ? AND notification_type = 'person'
               AND sent_at IS NULL AND digest_id IS NULL",
            [$digestId, $email]
        );

        $this->rebuildDigest(
            $digestId,
            'Pasiekėte ' . $dailyLimit . ' atskirų pranešimų dienos limitą. '
                . 'Žemiau pateikiami kiti susikaupę pranešimai.'
        );

        return $digestId;
    }

    /**
     * Groups notifications written before notification types existed.
     *
     * @param array<string, mixed> $notification
     */
    private function prepareLegacyFormDigest(array $notification, string $now): int
    {
        $email     = (string) $notification['email'];
        $journalNo = $notification['journal_no'];

        if ($journalNo === null || $journalNo === '') {
            $date     = substr((string) $notification['created_at'], 0, 10);
            $rows     = $this->db->query(
                "SELECT id FROM notifications
                 WHERE email = ? AND notification_type = 'legacy_form'
                   AND journal_no IS NULL AND substr(created_at, 1, 10) = ?
                   AND sent_at IS NULL AND digest_id IS NULL ORDER BY id",
                [$email, $date]
            )->getResultArray();
            $groupToken = $date;
            $linkSql    = "UPDATE notifications SET digest_id = ?
                 WHERE email = ? AND notification_type = 'legacy_form'
                   AND journal_no IS NULL AND substr(created_at, 1, 10) = ?
                   AND sent_at IS NULL AND digest_id IS NULL";
            $linkParams = [$email, $date];
        } else {
            $rows     = $this->db->query(
                "SELECT id FROM notifications
                 WHERE email = ? AND notification_type = 'legacy_form'
                   AND journal_no = ?
                   AND sent_at IS NULL AND digest_id IS NULL ORDER BY id",
                [$email, $journalNo]
            )->getResultArray();
            $groupToken = (string) $journalNo;
            $linkSql    = "UPDATE notifications SET digest_id = ?
                 WHERE email = ? AND notification_type = 'legacy_form'
                   AND journal_no = ?
                   AND sent_at IS NULL AND digest_id IS NULL";
            $linkParams = [$email, $journalNo];
        }

        if ($rows === []) {
            throw new RuntimeException('Legacy form notification disappeared before digesting.');
        }

        $queueKey = $this->queueKey('legacy-form', $email, $groupToken);
        $existing = $this->db->query('SELECT id, sent_at FROM notifications WHERE queue_key = ?', [$queueKey])->getRowArray();

        if ($existing !== null && $existing['sent_at'] !== null) {
            $queueKey = $this->queueKey('legacy-form', $email, $groupToken . ':' . $rows[0]['id']);
        }

        $digestId = $this->createDigest([
            'email'             => $email,
            'subject'           => $journalNo
                ? 'Ankstesnių pranešimų suvestinė – RC žurnalas ' . $journalNo
                : 'Ankstesnių juridinių asmenų pranešimų suvestinė',
            'journal_no'        => $journalNo,
            'notification_type' => 'legacy_form_digest',
            'queue_key'         => $queueKey,
            'available_at'      => null,
        ], $now);

        $this->db->query($linkSql, array_merge([$digestId], $linkParams));
        $this->rebuildDigest($digestId, 'Sujungti anksčiau į eilę įtraukti pranešimai.');

        return $digestId;
    }

    /**
     * @param array<string, mixed> $digest
     */
    private function createDigest(array $digest, string $now): int
    {
        $this->db->query(
            'INSERT OR IGNORE INTO notifications
                (email, person, subject, content, created_at, journal_no, notification_type, queue_key, available_at)
             VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?)',
            [
                $digest['email'],
                $digest['subject'],
                '',
                $now,
                $digest['journal_no'],
                $digest['notification_type'],
                $digest['queue_key'],
                $digest['available_at'],
            ]
        );

        $row = $this->db->query('SELECT id FROM notifications WHERE queue_key = ?', [$digest['queue_key']])->getRowArray();

        if ($row === null) {
            throw new RuntimeException('Could not retrieve the created notification digest.');
        }

        return (int) $row['id'];
    }

    /**
     * Rewrites the body of a digest from the notifications collected in it.
     */
    private function rebuildDigest(int $digestId, string $summary): void
    {
        $rows = $this->db->query(
            'SELECT subject, content FROM notifications
             WHERE digest_id = ? AND sent_at IS NULL ORDER BY id',
            [$digestId]
        )->getResultArray();

        if ($rows === []) {
            return;
        }

        $content = '<p>' . htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        foreach ($rows as $row) {
            $content .= '<article><h3>' . htmlspecialchars((string) $row['subject'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</h3>' . (string) $row['content'] . '</article>';
        }

        $this->db->query(
            'UPDATE notifications SET content = ? WHERE id = ? AND sent_at IS NULL',
            [$content, $digestId]
        );
    }

    /**
     * Marks a digest and the notifications collected in it as sent.
     */
    private function markSent(int $id, string $sentAt): void
    {
        $this->db->transBegin();

        try {
            $this->db->query('UPDATE notifications SET sent_at = ? WHERE id = ? AND sent_at IS NULL', [$sentAt, $id]);
            $this->db->query('UPDATE notifications SET sent_at = ? WHERE digest_id = ? AND sent_at IS NULL', [$sentAt, $id]);
            $this->db->transCommit();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    private function exec(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            throw new RuntimeException('Notification database operation failed.');
        }
    }
}
