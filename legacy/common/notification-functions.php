<?php

function notificationExec($db, string $sql): void
{
    if ($db->exec($sql) === false) {
        throw new RuntimeException('Notification database operation failed: ' . $db->lastErrorMsg());
    }
}

function ensureNotificationSchema($db): void
{
    notificationExec($db, "CREATE TABLE IF NOT EXISTS notifications (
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
    $result = $db->query('PRAGMA table_info(notifications)');
    if (!$result) {
        throw new RuntimeException('Could not inspect notification schema: ' . $db->lastErrorMsg());
    }
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $columns[$row['name']] = true;
    }
    foreach ([
        'journal_no' => 'TEXT',
        'notification_type' => 'TEXT',
        'queue_key' => 'TEXT',
        'digest_id' => 'INTEGER',
        'available_at' => 'TEXT',
    ] as $column => $type) {
        if (!isset($columns[$column])) {
            notificationExec($db, "ALTER TABLE notifications ADD COLUMN $column $type");
        }
    }

    notificationExec($db, "UPDATE notifications
        SET notification_type = CASE WHEN person IS NULL THEN 'legacy_form' ELSE 'person' END
        WHERE notification_type IS NULL OR notification_type = ''");
    notificationExec($db, 'CREATE UNIQUE INDEX IF NOT EXISTS idx_notifications_queue_key ON notifications(queue_key)');
    notificationExec($db, 'CREATE INDEX IF NOT EXISTS idx_notifications_pending ON notifications(sent_at, available_at, digest_id, id)');
    notificationExec($db, 'CREATE INDEX IF NOT EXISTS idx_notifications_email_type_sent ON notifications(email, notification_type, sent_at)');

    $legacyRows = $db->query("SELECT id, content FROM notifications
        WHERE notification_type = 'legacy_form' AND journal_no IS NULL AND sent_at IS NULL");
    if (!$legacyRows) {
        throw new RuntimeException('Could not inspect legacy form notifications: ' . $db->lastErrorMsg());
    }
    $update = $db->prepare('UPDATE notifications SET journal_no = :journal_no WHERE id = :id');
    if (!$update) {
        throw new RuntimeException('Could not prepare legacy journal migration: ' . $db->lastErrorMsg());
    }
    while ($row = $legacyRows->fetchArray(SQLITE3_ASSOC)) {
        $journalNo = notificationExtractJournalNumber((string) $row['content']);
        $update->bindValue(':journal_no', $journalNo ?? '', SQLITE3_TEXT);
        $update->bindValue(':id', (int) $row['id'], SQLITE3_INTEGER);
        if (!$update->execute()) {
            throw new RuntimeException('Could not migrate legacy journal number: ' . $db->lastErrorMsg());
        }
    }
}

function notificationExtractJournalNumber(string $content): ?string
{
    $plainText = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (preg_match('/RC informacinių pranešimų žurnalo numeris:\s*([^\s<]+)/u', $plainText, $matches)) {
        return trim($matches[1]);
    }
    return null;
}

function getFormSubscriptionEntityCount($db, int $formCode): int
{
    $statement = $db->prepare('SELECT COUNT(*) AS count FROM persons
        WHERE form_kodas = :form_code AND COALESCE(stat_kodas, 0) != :deregistered');
    if (!$statement) {
        throw new RuntimeException('Could not prepare legal form entity count: ' . $db->lastErrorMsg());
    }
    $statement->bindValue(':form_code', $formCode, SQLITE3_INTEGER);
    $statement->bindValue(':deregistered', (int) DISREG_STATUS_CODE, SQLITE3_INTEGER);
    $result = $statement->execute();
    if (!$result) {
        throw new RuntimeException('Could not count legal form entities: ' . $db->lastErrorMsg());
    }
    $row = $result->fetchArray(SQLITE3_ASSOC);
    return (int) ($row['count'] ?? 0);
}

function notificationQueueKey(string $type, string $email, string $key): string
{
    return $type . ':' . hash('sha256', strtolower(trim($email)) . "\0" . $key);
}

function enqueueNotification($db, array $notification): bool
{
    $statement = $db->prepare('INSERT OR IGNORE INTO notifications
        (email, person, subject, content, created_at, journal_no, notification_type, queue_key, available_at)
        VALUES (:email, :person, :subject, :content, :created_at, :journal_no, :notification_type, :queue_key, :available_at)');
    if (!$statement) {
        throw new RuntimeException('Could not prepare notification insert: ' . $db->lastErrorMsg());
    }
    $statement->bindValue(':email', $notification['email'], SQLITE3_TEXT);
    $statement->bindValue(':person', $notification['person'], $notification['person'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $statement->bindValue(':subject', $notification['subject'], SQLITE3_TEXT);
    $statement->bindValue(':content', $notification['content'], SQLITE3_TEXT);
    $statement->bindValue(':created_at', $notification['created_at'], SQLITE3_TEXT);
    $statement->bindValue(':journal_no', $notification['journal_no'], $notification['journal_no'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $statement->bindValue(':notification_type', $notification['notification_type'], SQLITE3_TEXT);
    $statement->bindValue(':queue_key', $notification['queue_key'], SQLITE3_TEXT);
    $statement->bindValue(':available_at', $notification['available_at'], $notification['available_at'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
    if (!$statement->execute()) {
        throw new RuntimeException('Could not queue notification: ' . $db->lastErrorMsg());
    }
    return $db->changes() === 1;
}

function queueJournalNotifications($db, array $journalEntries): int
{
    $subscriptionQuery = $db->prepare('
        SELECT email, subscription_type
        FROM subscriptions
        WHERE verified = 1
          AND (
              (subscription_type = \'person\' AND ja_kodas = :ja_kodas)
              OR
              (subscription_type = \'form\' AND form_kodas = (
                  SELECT form_kodas FROM persons WHERE ja_kodas = :ja_kodas
              ))
          )
    ');
    if (!$subscriptionQuery) {
        throw new RuntimeException('Could not prepare subscription lookup: ' . $db->lastErrorMsg());
    }

    $personNotifications = [];
    $formDigests = [];
    foreach ($journalEntries as $entry) {
        $personCode = (int) $entry['ja_kodas'];
        $journalNo = (string) ($entry['journal_no'] ?? '');
        $eventKey = hash('sha256', $journalNo . "\0" . $personCode . "\0"
            . (string) $entry['ja_pavadinimas'] . "\0" . (string) $entry['section'] . "\0" . (string) $entry['content']);
        $name = htmlspecialchars((string) $entry['ja_pavadinimas'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $journalNoHtml = htmlspecialchars($journalNo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $eventContent = '<article><h3>' . $name . '</h3><div>' . trim((string) $entry['content']) . '</div>'
            . '<p>RC informacinių pranešimų žurnalo numeris: ' . $journalNoHtml
            . '<br>Žurnalo sekcija: <strong>' . htmlspecialchars((string) $entry['section'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>'
            . '<br><a href="' . RC_WEB . JOURNAL_LIST_URL . '">RC žurnalų puslapis</a></p></article>';

        $subscriptionQuery->bindValue(':ja_kodas', $personCode, SQLITE3_INTEGER);
        $subscriptions = $subscriptionQuery->execute();
        if (!$subscriptions) {
            throw new RuntimeException('Could not retrieve subscriptions: ' . $db->lastErrorMsg());
        }
        $directRecipients = [];
        $formRecipients = [];
        while ($subscription = $subscriptions->fetchArray(SQLITE3_ASSOC)) {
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
                'email' => $email,
                'person' => $personCode,
                'subject' => 'Naujas pranešimas apie juridinį asmenį ' . $entry['ja_pavadinimas'],
                'content' => $eventContent,
                'journal_no' => $journalNo,
                'queue_key' => notificationQueueKey('person', $email, $journalNo . "\0" . $eventKey),
            ];
        }

        foreach ($formRecipients as $emailKey => $email) {
            if (isset($directRecipients[$emailKey])) {
                continue;
            }
            $groupKey = $emailKey . "\0" . $journalNo;
            if (!isset($formDigests[$groupKey])) {
                $formDigests[$groupKey] = [
                    'email' => $email,
                    'journal_no' => $journalNo,
                    'events' => [],
                ];
            }
            $formDigests[$groupKey]['events'][$eventKey] = $eventContent;
        }
    }

    $createdAt = date('Y-m-d H:i:s');
    $queued = 0;
    foreach ($personNotifications as $notification) {
        $queued += enqueueNotification($db, [
            'email' => $notification['email'],
            'person' => $notification['person'],
            'subject' => $notification['subject'],
            'content' => $notification['content'],
            'created_at' => $createdAt,
            'journal_no' => $notification['journal_no'],
            'notification_type' => 'person',
            'queue_key' => $notification['queue_key'],
            'available_at' => null,
        ]) ? 1 : 0;
    }
    foreach ($formDigests as $digest) {
        $journalNo = $digest['journal_no'];
        $subject = 'Nauji pranešimai pagal teisinę formą – RC žurnalas ' . $journalNo;
        $content = '<p>Šiame Registrų centro informaciniame žurnale rasta ' . count($digest['events'])
            . ' pranešimų apie prenumeruojamos teisinės formos juridinius asmenis.</p>'
            . implode("\n", $digest['events']);
        $queued += enqueueNotification($db, [
            'email' => $digest['email'],
            'person' => null,
            'subject' => $subject,
            'content' => $content,
            'created_at' => $createdAt,
            'journal_no' => $journalNo,
            'notification_type' => 'form_digest',
            'queue_key' => notificationQueueKey('form', $digest['email'], $journalNo),
            'available_at' => null,
        ]) ? 1 : 0;
    }
    return $queued;
}

function notificationRowsDigestContent(array $rows, string $summary): string
{
    $content = '<p>' . htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
    foreach ($rows as $row) {
        $content .= '<article><h3>' . htmlspecialchars((string) $row['subject'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</h3>' . (string) $row['content'] . '</article>';
    }
    return $content;
}

function notificationQueryRows($db, string $sql, array $parameters): array
{
    $statement = $db->prepare($sql);
    if (!$statement) {
        throw new RuntimeException('Could not prepare notification query: ' . $db->lastErrorMsg());
    }
    foreach ($parameters as $name => $value) {
        $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : ($value === null ? SQLITE3_NULL : SQLITE3_TEXT));
    }
    $result = $statement->execute();
    if (!$result) {
        throw new RuntimeException('Could not execute notification query: ' . $db->lastErrorMsg());
    }
    $rows = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $rows[] = $row;
    }
    return $rows;
}

function notificationRebuildDigest($db, int $digestId, string $summary): void
{
    $rows = notificationQueryRows($db, 'SELECT subject, content FROM notifications
        WHERE digest_id = :digest_id AND sent_at IS NULL ORDER BY id', [':digest_id' => $digestId]);
    if (!$rows) {
        return;
    }
    $statement = $db->prepare('UPDATE notifications SET content = :content WHERE id = :id AND sent_at IS NULL');
    if (!$statement) {
        throw new RuntimeException('Could not prepare digest update: ' . $db->lastErrorMsg());
    }
    $statement->bindValue(':content', notificationRowsDigestContent($rows, $summary), SQLITE3_TEXT);
    $statement->bindValue(':id', $digestId, SQLITE3_INTEGER);
    if (!$statement->execute()) {
        throw new RuntimeException('Could not update notification digest: ' . $db->lastErrorMsg());
    }
}

function notificationCreateDigest($db, array $digest, string $now): int
{
    $insert = $db->prepare('INSERT OR IGNORE INTO notifications
        (email, person, subject, content, created_at, journal_no, notification_type, queue_key, available_at)
        VALUES (:email, NULL, :subject, :content, :created_at, :journal_no, :notification_type, :queue_key, :available_at)');
    if (!$insert) {
        throw new RuntimeException('Could not prepare digest insert: ' . $db->lastErrorMsg());
    }
    foreach ([
        ':email' => $digest['email'],
        ':subject' => $digest['subject'],
        ':content' => '',
        ':created_at' => $now,
        ':journal_no' => $digest['journal_no'],
        ':notification_type' => $digest['notification_type'],
        ':queue_key' => $digest['queue_key'],
        ':available_at' => $digest['available_at'],
    ] as $name => $value) {
        $insert->bindValue($name, $value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT);
    }
    if (!$insert->execute()) {
        throw new RuntimeException('Could not create notification digest: ' . $db->lastErrorMsg());
    }
    $rows = notificationQueryRows($db, 'SELECT id FROM notifications WHERE queue_key = :queue_key', [':queue_key' => $digest['queue_key']]);
    if (!$rows) {
        throw new RuntimeException('Could not retrieve created notification digest.');
    }
    return (int) $rows[0]['id'];
}

function notificationPrepareOverflowDigest($db, string $email, string $today, string $tomorrow, string $now, int $dailyLimit): int
{
    $sentToday = notificationQueryRows($db, "SELECT id FROM notifications
        WHERE email = :email AND notification_type = 'overflow_digest'
          AND sent_at >= :day_start AND sent_at < :day_end LIMIT 1", [
        ':email' => $email,
        ':day_start' => $today . ' 00:00:00',
        ':day_end' => $tomorrow . ' 00:00:00',
    ]);
    $digestDate = $sentToday ? $tomorrow : $today;
    $availableAt = $digestDate . ' 00:00:00';
    $queueKey = notificationQueueKey('overflow', $email, $digestDate);
    $digestId = notificationCreateDigest($db, [
        'email' => $email,
        'subject' => 'Dienos juridinių asmenų pranešimų suvestinė',
        'journal_no' => null,
        'notification_type' => 'overflow_digest',
        'queue_key' => $queueKey,
        'available_at' => $availableAt,
    ], $now);
    $digestState = notificationQueryRows($db, 'SELECT sent_at FROM notifications WHERE id = :id', [':id' => $digestId]);
    if ($digestState[0]['sent_at'] !== null) {
        $digestDate = $tomorrow;
        $availableAt = $digestDate . ' 00:00:00';
        $digestId = notificationCreateDigest($db, [
            'email' => $email,
            'subject' => 'Dienos juridinių asmenų pranešimų suvestinė',
            'journal_no' => null,
            'notification_type' => 'overflow_digest',
            'queue_key' => notificationQueueKey('overflow', $email, $digestDate . ':' . $now),
            'available_at' => $availableAt,
        ], $now);
    }

    $link = $db->prepare("UPDATE notifications SET digest_id = :digest_id
        WHERE email = :email AND notification_type = 'person'
          AND sent_at IS NULL AND digest_id IS NULL");
    if (!$link) {
        throw new RuntimeException('Could not prepare overflow digest links: ' . $db->lastErrorMsg());
    }
    $link->bindValue(':digest_id', $digestId, SQLITE3_INTEGER);
    $link->bindValue(':email', $email, SQLITE3_TEXT);
    if (!$link->execute()) {
        throw new RuntimeException('Could not link overflow notifications: ' . $db->lastErrorMsg());
    }
    notificationRebuildDigest(
        $db,
        $digestId,
        'Pasiekėte ' . $dailyLimit . ' atskirų pranešimų dienos limitą. '
            . 'Žemiau pateikiami kiti susikaupę pranešimai.'
    );
    return $digestId;
}

function notificationPrepareLegacyFormDigest($db, array $notification, string $now): int
{
    $email = (string) $notification['email'];
    $journalNo = $notification['journal_no'];
    if ($journalNo === null || $journalNo === '') {
        $date = substr((string) $notification['created_at'], 0, 10);
        $rows = notificationQueryRows($db, "SELECT id FROM notifications
            WHERE email = :email AND notification_type = 'legacy_form'
              AND journal_no IS NULL AND substr(created_at, 1, 10) = :date
              AND sent_at IS NULL AND digest_id IS NULL ORDER BY id", [
            ':email' => $email,
            ':date' => $date,
        ]);
        $groupToken = $date;
        $linkSql = "UPDATE notifications SET digest_id = :digest_id
            WHERE email = :email AND notification_type = 'legacy_form'
              AND journal_no IS NULL AND substr(created_at, 1, 10) = :date
              AND sent_at IS NULL AND digest_id IS NULL";
        $linkParameters = [':email' => $email, ':date' => $date];
    } else {
        $rows = notificationQueryRows($db, "SELECT id FROM notifications
            WHERE email = :email AND notification_type = 'legacy_form'
              AND journal_no = :journal_no
              AND sent_at IS NULL AND digest_id IS NULL ORDER BY id", [
            ':email' => $email,
            ':journal_no' => $journalNo,
        ]);
        $groupToken = (string) $journalNo;
        $linkSql = "UPDATE notifications SET digest_id = :digest_id
            WHERE email = :email AND notification_type = 'legacy_form'
              AND journal_no = :journal_no
              AND sent_at IS NULL AND digest_id IS NULL";
        $linkParameters = [':email' => $email, ':journal_no' => $journalNo];
    }
    if (!$rows) {
        throw new RuntimeException('Legacy form notification disappeared before digesting.');
    }

    $queueKey = notificationQueueKey('legacy-form', $email, $groupToken);
    $existing = notificationQueryRows($db, 'SELECT id, sent_at FROM notifications WHERE queue_key = :queue_key', [':queue_key' => $queueKey]);
    if ($existing && $existing[0]['sent_at'] !== null) {
        $queueKey = notificationQueueKey('legacy-form', $email, $groupToken . ':' . $rows[0]['id']);
    }
    $digestId = notificationCreateDigest($db, [
        'email' => $email,
        'subject' => $journalNo
            ? 'Ankstesnių pranešimų suvestinė – RC žurnalas ' . $journalNo
            : 'Ankstesnių juridinių asmenų pranešimų suvestinė',
        'journal_no' => $journalNo,
        'notification_type' => 'legacy_form_digest',
        'queue_key' => $queueKey,
        'available_at' => null,
    ], $now);

    $link = $db->prepare($linkSql);
    if (!$link) {
        throw new RuntimeException('Could not prepare legacy digest links: ' . $db->lastErrorMsg());
    }
    $link->bindValue(':digest_id', $digestId, SQLITE3_INTEGER);
    foreach ($linkParameters as $name => $value) {
        $link->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    if (!$link->execute()) {
        throw new RuntimeException('Could not link legacy form notifications: ' . $db->lastErrorMsg());
    }
    notificationRebuildDigest($db, $digestId, 'Sujungti anksčiau į eilę įtraukti pranešimai.');
    return $digestId;
}

function notificationGetNextPending($db, string $now, array $excludedIds): ?array
{
    $sql = 'SELECT * FROM notifications
        WHERE sent_at IS NULL AND digest_id IS NULL
          AND (available_at IS NULL OR available_at <= :now)';
    $parameters = [':now' => $now];
    foreach (array_values($excludedIds) as $index => $id) {
        $name = ':excluded_' . $index;
        $sql .= ' AND id != ' . $name;
        $parameters[$name] = (int) $id;
    }
    $sql .= ' ORDER BY id LIMIT 1';
    $rows = notificationQueryRows($db, $sql, $parameters);
    return $rows[0] ?? null;
}

function notificationMarkDigestSent($db, int $id, string $sentAt): void
{
    notificationExec($db, 'BEGIN IMMEDIATE');
    try {
        $statement = $db->prepare('UPDATE notifications SET sent_at = :sent_at WHERE id = :id AND sent_at IS NULL');
        if (!$statement) {
            throw new RuntimeException('Could not prepare notification sent update: ' . $db->lastErrorMsg());
        }
        $statement->bindValue(':sent_at', $sentAt, SQLITE3_TEXT);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        if (!$statement->execute()) {
            throw new RuntimeException('Could not mark notification sent: ' . $db->lastErrorMsg());
        }

        $children = $db->prepare('UPDATE notifications SET sent_at = :sent_at WHERE digest_id = :id AND sent_at IS NULL');
        if (!$children) {
            throw new RuntimeException('Could not prepare digest source updates: ' . $db->lastErrorMsg());
        }
        $children->bindValue(':sent_at', $sentAt, SQLITE3_TEXT);
        $children->bindValue(':id', $id, SQLITE3_INTEGER);
        if (!$children->execute()) {
            throw new RuntimeException('Could not mark digest source notifications sent: ' . $db->lastErrorMsg());
        }
        notificationExec($db, 'COMMIT');
    } catch (Throwable $exception) {
        $db->exec('ROLLBACK');
        throw $exception;
    }
}

function sendPendingNotificationBatch($db, callable $sendEmail, int $batchLimit, int $dailyLimit, ?string $now = null): array
{
    if ($batchLimit < 1 || $dailyLimit < 1) {
        throw new InvalidArgumentException('Email batch and daily limits must be positive.');
    }
    $now = $now ?? date('Y-m-d H:i:s');
    $today = substr($now, 0, 10);
    $tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
    $sentCount = 0;
    $failedCount = 0;
    $attemptCount = 0;
    $excludedIds = [];

    while ($attemptCount < $batchLimit) {
        $notification = notificationGetNextPending($db, $now, $excludedIds);
        if ($notification === null) {
            break;
        }
        $type = $notification['notification_type'] ?: ($notification['person'] === null ? 'legacy_form' : 'person');
        if ($type === 'legacy_form') {
            $digestId = notificationPrepareLegacyFormDigest($db, $notification, $now);
            $notification = notificationQueryRows($db, 'SELECT * FROM notifications WHERE id = :id', [':id' => $digestId])[0];
        } elseif ($type === 'person') {
            $sentToday = notificationQueryRows($db, "SELECT COUNT(*) AS count FROM notifications
                WHERE email = :email AND notification_type = 'person'
                  AND sent_at >= :day_start AND sent_at < :day_end AND digest_id IS NULL", [
                ':email' => $notification['email'],
                ':day_start' => $today . ' 00:00:00',
                ':day_end' => $tomorrow . ' 00:00:00',
            ]);
            if ((int) $sentToday[0]['count'] >= $dailyLimit) {
                $digestId = notificationPrepareOverflowDigest(
                    $db,
                    (string) $notification['email'],
                    $today,
                    $tomorrow,
                    $now,
                    $dailyLimit
                );
                $digest = notificationQueryRows($db, 'SELECT * FROM notifications WHERE id = :id', [':id' => $digestId])[0];
                if ($digest['available_at'] !== null && $digest['available_at'] > $now) {
                    $excludedIds[] = (int) $notification['id'];
                    continue;
                }
                $notification = $digest;
            }
        }

        $attemptCount++;
        if (!$sendEmail((string) $notification['email'], (string) $notification['subject'], (string) $notification['content'])) {
            $failedCount++;
            $excludedIds[] = (int) $notification['id'];
            continue;
        }
        notificationMarkDigestSent($db, (int) $notification['id'], $now);
        $sentCount++;
    }

    return [
        'sent' => $sentCount,
        'failed' => $failedCount,
        'attempted' => $attemptCount,
    ];
}
