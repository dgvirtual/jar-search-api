<?php

namespace Tests\Unit;

use App\Libraries\NotificationService;
use App\Models\PersonModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Tests of the notification queue and of the batch sender.
 *
 * @internal
 */
final class NotificationServiceTest extends CIUnitTestCase
{
    /**
     * @var \CodeIgniter\Database\BaseConnection
     */
    private $connection;

    private NotificationService $notifications;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection    = db_connect();
        $this->notifications = new NotificationService($this->connection);
        $this->notifications->ensureSchema();
    }

    protected function tearDown(): void
    {
        foreach (['notifications', 'persons', 'subscriptions', 'forms'] as $table) {
            $this->connection->query('DROP TABLE IF EXISTS ' . $table);
        }

        parent::tearDown();
    }

    public function testJournalEntriesBecomeOneAlertPerPersonAndOneDigestPerForm(): void
    {
        $this->seedSubscriptions();

        $queued = $this->notifications->queueJournalNotifications($this->journalEntries());

        $this->assertSame(2, $queued);

        $rows = $this->connection
            ->query('SELECT notification_type, content FROM notifications ORDER BY id')
            ->getResultArray();

        $this->assertCount(2, $rows);
        $this->assertSame('person', $rows[0]['notification_type']);
        $this->assertSame('form_digest', $rows[1]['notification_type']);
        $this->assertStringContainsString('First company', $rows[1]['content']);
        $this->assertStringContainsString('Second company', $rows[1]['content']);
    }

    public function testReprocessingAJournalDoesNotDuplicateAlerts(): void
    {
        $this->seedSubscriptions();

        $this->notifications->queueJournalNotifications($this->journalEntries());

        $this->assertSame(0, $this->notifications->queueJournalNotifications($this->journalEntries()));
    }

    public function testFormSizeExcludesDeregisteredPersons(): void
    {
        $this->seedSubscriptions();

        $this->assertSame(2, (new PersonModel())->activeCountByForm(310));
    }

    public function testBatchSizeAndDailyLimitAreRespected(): void
    {
        for ($index = 1; $index <= 7; $index++) {
            $this->insertNotification(['person' => (string) (100000000 + $index), 'queue_key' => 'person-' . $index]);
        }

        $sent  = [];
        $send  = static function (string $email, string $subject, string $content) use (&$sent): bool {
            $sent[] = [$email, $subject, $content];

            return true;
        };

        $first = $this->notifications->sendPendingBatch($send, 5, 5, '2026-12-04 12:00:00');
        $this->assertSame(5, $first['sent']);
        $this->assertSame(5, $first['attempted']);

        // The remaining two alerts are combined into one overflow digest.
        $overflow = $this->notifications->sendPendingBatch($send, 5, 5, '2026-12-04 12:30:00');
        $this->assertSame(1, $overflow['sent']);
        $this->assertStringContainsString('suvestinė', $sent[5][1]);
        $this->assertSame(0, $this->pendingCount());
    }

    public function testSecondOverflowDigestWaitsForTheNextDay(): void
    {
        for ($index = 1; $index <= 7; $index++) {
            $this->insertNotification(['person' => (string) (100000000 + $index), 'queue_key' => 'person-' . $index]);
        }

        $send = static fn (string $email, string $subject, string $content): bool => true;

        $this->notifications->sendPendingBatch($send, 5, 5, '2026-12-04 12:00:00');
        $this->notifications->sendPendingBatch($send, 5, 5, '2026-12-04 12:30:00');

        $this->insertNotification(['person' => '100000099', 'queue_key' => 'later-1']);
        $this->insertNotification(['person' => '100000098', 'queue_key' => 'later-2']);

        $deferred = $this->notifications->sendPendingBatch($send, 5, 5, '2026-12-04 13:00:00');
        $this->assertSame(0, $deferred['sent']);

        $nextDay = $this->notifications->sendPendingBatch($send, 5, 5, '2026-12-05 09:00:00');
        $this->assertSame(1, $nextDay['sent']);
    }

    public function testLegacyFormAlertsAreConsolidatedIntoADigest(): void
    {
        $db = $this->connection;

        $db->query('DROP TABLE IF EXISTS notifications');
        $db->query('CREATE TABLE notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT,
            person TEXT,
            subject TEXT,
            content TEXT,
            sent_at TEXT,
            created_at TEXT
        )');

        foreach (['One old form alert', 'Another old form alert'] as $subject) {
            $db->query(
                'INSERT INTO notifications (email, person, subject, content, created_at) VALUES (?, NULL, ?, ?, ?)',
                [
                    'legacy@example.test',
                    $subject,
                    '<p>RC informacinių pranešimų žurnalo numeris: J-OLD</p>',
                    '2026-12-03 10:00:00',
                ]
            );
        }

        // The schema upgrade has to recognise the old rows as form alerts.
        $this->notifications->ensureSchema();

        $sent = [];
        $result = $this->notifications->sendPendingBatch(
            static function (string $email, string $subject, string $content) use (&$sent): bool {
                $sent[] = [$email, $subject, $content];

                return true;
            },
            5,
            5,
            '2026-12-04 12:00:00'
        );

        $this->assertSame(1, $result['sent']);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('One old form alert', $sent[0][2]);
        $this->assertStringContainsString('Another old form alert', $sent[0][2]);
        $this->assertSame(0, $this->pendingCount());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journalEntries(): array
    {
        return [
            [
                'ja_kodas'       => 100000001,
                'ja_pavadinimas' => 'First company',
                'journal_no'     => 'J-1',
                'section'        => 'Changes',
                'content'        => '<p>First change</p>',
            ],
            [
                'ja_kodas'       => 100000002,
                'ja_pavadinimas' => 'Second company',
                'journal_no'     => 'J-1',
                'section'        => 'Changes',
                'content'        => '<p>Second change</p>',
            ],
        ];
    }

    private function seedSubscriptions(): void
    {
        $db = $this->connection;

        $db->query('CREATE TABLE persons (ja_kodas INTEGER PRIMARY KEY, form_kodas INTEGER, stat_kodas INTEGER)');
        $db->query('CREATE TABLE subscriptions (
            email TEXT, ja_kodas INTEGER, form_kodas INTEGER, subscription_type TEXT, verified INTEGER
        )');

        $db->query('INSERT INTO persons VALUES (100000001, 310, 0), (100000002, 310, 0), (100000003, 310, 10)');
        $db->query("INSERT INTO subscriptions VALUES
            ('forms@example.test', NULL, 310, 'form', 1),
            ('person@example.test', 100000001, NULL, 'person', 1)");
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertNotification(array $row): void
    {
        $this->connection->query(
            'INSERT INTO notifications
                (email, person, subject, content, created_at, journal_no, notification_type, queue_key, available_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            array_values(array_merge([
                'email'             => 'recipient@example.test',
                'person'            => null,
                'subject'           => 'Test alert',
                'content'           => '<p>Test content</p>',
                'created_at'        => '2026-12-04 09:00:00',
                'journal_no'        => 'J-1',
                'notification_type' => 'person',
                'queue_key'         => null,
                'available_at'      => null,
            ], $row))
        );
    }

    private function pendingCount(): int
    {
        return (int) $this->connection
            ->query('SELECT COUNT(*) AS count FROM notifications WHERE sent_at IS NULL')
            ->getRowArray()['count'];
    }
}
