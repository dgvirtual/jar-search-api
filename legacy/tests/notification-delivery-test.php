<?php

require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'common/classes.php');
require_once(BASE_DIR . 'common/notification-functions.php');

function assertNotificationTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function notificationTestDatabase(): mySQLite3
{
    $db = new mySQLite3(':memory:');
    ensureNotificationSchema($db);
    return $db;
}

function insertNotificationTestRow($db, array $row): void
{
    $notification = array_merge([
        'email' => 'recipient@example.test',
        'person' => null,
        'subject' => 'Test alert',
        'content' => '<p>Test content</p>',
        'created_at' => '2026-12-04 09:00:00',
        'journal_no' => 'J-1',
        'notification_type' => 'person',
        'queue_key' => null,
        'available_at' => null,
    ], $row);
    enqueueNotification($db, $notification);
}

$queueDb = notificationTestDatabase();
$queueDb->exec('CREATE TABLE persons (ja_kodas INTEGER PRIMARY KEY, form_kodas INTEGER, stat_kodas INTEGER)');
$queueDb->exec('CREATE TABLE subscriptions (
    email TEXT, ja_kodas INTEGER, form_kodas INTEGER, subscription_type TEXT, verified INTEGER
)');
$queueDb->exec("INSERT INTO persons VALUES (100000001, 310, 0), (100000002, 310, 0), (100000003, 310, 10)");
$queueDb->exec("INSERT INTO subscriptions VALUES
    ('forms@example.test', NULL, 310, 'form', 1),
    ('person@example.test', 100000001, NULL, 'person', 1)");

$journalEntries = [
    [
        'ja_kodas' => 100000001,
        'ja_pavadinimas' => 'First company',
        'journal_no' => 'J-1',
        'section' => 'Changes',
        'content' => '<p>First change</p>',
    ],
    [
        'ja_kodas' => 100000002,
        'ja_pavadinimas' => 'Second company',
        'journal_no' => 'J-1',
        'section' => 'Changes',
        'content' => '<p>Second change</p>',
    ],
];

assertNotificationTest(queueJournalNotifications($queueDb, $journalEntries) === 2, 'Expected one person alert and one form digest.');
$queuedTypes = notificationQueryRows($queueDb, 'SELECT notification_type, content FROM notifications ORDER BY id', []);
assertNotificationTest(count($queuedTypes) === 2, 'Expected two notification rows.');
assertNotificationTest($queuedTypes[0]['notification_type'] === 'person', 'Person subscriptions should remain individual alerts.');
assertNotificationTest($queuedTypes[1]['notification_type'] === 'form_digest', 'Form subscriptions should be grouped into a journal digest.');
assertNotificationTest(strpos($queuedTypes[1]['content'], 'First company') !== false
    && strpos($queuedTypes[1]['content'], 'Second company') !== false, 'Form digest should include all matching entities.');
assertNotificationTest(queueJournalNotifications($queueDb, $journalEntries) === 0, 'Reprocessing a journal must not enqueue duplicate alerts.');
assertNotificationTest(getFormSubscriptionEntityCount($queueDb, 310) === 2, 'Form size should exclude deregistered entities.');
$queueDb->close();

$senderDb = notificationTestDatabase();
for ($index = 1; $index <= 7; $index++) {
    insertNotificationTestRow($senderDb, [
        'person' => (string) (100000000 + $index),
        'subject' => 'Person ' . $index,
        'queue_key' => 'person-' . $index,
    ]);
}
$sentEmails = [];
$send = function (string $email, string $subject, string $content) use (&$sentEmails): bool {
    $sentEmails[] = [$email, $subject, $content];
    return true;
};
$firstBatch = sendPendingNotificationBatch($senderDb, $send, 5, 5, '2026-12-04 12:00:00');
assertNotificationTest($firstBatch['sent'] === 5 && $firstBatch['attempted'] === 5, 'Sender must respect the per-run batch size.');
$overflowBatch = sendPendingNotificationBatch($senderDb, $send, 5, 5, '2026-12-04 12:30:00');
assertNotificationTest($overflowBatch['sent'] === 1, 'Alerts beyond the daily cap should be combined into one digest.');
assertNotificationTest(strpos($sentEmails[5][1], 'suvestinė') !== false, 'Overflow delivery should use a digest subject.');
assertNotificationTest((int) $senderDb->querySingle('SELECT COUNT(*) FROM notifications WHERE sent_at IS NULL') === 0, 'The overflow digest should handle all remaining alerts.');

insertNotificationTestRow($senderDb, ['person' => '100000099', 'queue_key' => 'later-1']);
insertNotificationTestRow($senderDb, ['person' => '100000098', 'queue_key' => 'later-2']);
$deferredBatch = sendPendingNotificationBatch($senderDb, $send, 5, 5, '2026-12-04 13:00:00');
assertNotificationTest($deferredBatch['sent'] === 0, 'A second overflow digest must wait until the next day.');
$nextDayBatch = sendPendingNotificationBatch($senderDb, $send, 5, 5, '2026-12-05 09:00:00');
assertNotificationTest($nextDayBatch['sent'] === 1, 'Deferred overflow alerts should be delivered the next day as a digest.');
$senderDb->close();

$legacyDb = new mySQLite3(':memory:');
$legacyDb->exec('CREATE TABLE notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT,
    person TEXT COLLATE utf8_lithuanian_ci,
    subject TEXT COLLATE utf8_lithuanian_ci,
    content TEXT COLLATE utf8_lithuanian_ci,
    sent_at TEXT,
    created_at TEXT
)');
$insertLegacy = $legacyDb->prepare('INSERT INTO notifications (email, person, subject, content, created_at)
    VALUES (:email, NULL, :subject, :content, :created_at)');
foreach (['One old form alert', 'Another old form alert'] as $subject) {
    $insertLegacy->bindValue(':email', 'legacy@example.test', SQLITE3_TEXT);
    $insertLegacy->bindValue(':subject', $subject, SQLITE3_TEXT);
    $insertLegacy->bindValue(':content', '<p>RC informacinių pranešimų žurnalo numeris: J-OLD</p>', SQLITE3_TEXT);
    $insertLegacy->bindValue(':created_at', '2026-12-03 10:00:00', SQLITE3_TEXT);
    $insertLegacy->execute();
}
ensureNotificationSchema($legacyDb);
$legacySent = [];
$legacyResult = sendPendingNotificationBatch(
    $legacyDb,
    function (string $email, string $subject, string $content) use (&$legacySent): bool {
        $legacySent[] = [$email, $subject, $content];
        return true;
    },
    5,
    5,
    '2026-12-04 12:00:00'
);
assertNotificationTest($legacyResult['sent'] === 1 && count($legacySent) === 1, 'Existing form alerts should be consolidated into one digest.');
assertNotificationTest(strpos($legacySent[0][2], 'One old form alert') !== false
    && strpos($legacySent[0][2], 'Another old form alert') !== false, 'Legacy digest must preserve all queued alert content.');
assertNotificationTest((int) $legacyDb->querySingle('SELECT COUNT(*) FROM notifications WHERE sent_at IS NULL') === 0, 'Legacy digest should mark its source rows handled.');
$legacyDb->close();

echo "Notification delivery tests passed." . PHP_EOL;
