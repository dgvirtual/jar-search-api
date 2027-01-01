<?php

require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'data/data-functions.php');
require_once(BASE_DIR . 'common/classes.php');
require_once(BASE_DIR . 'common/functions.php');
require_once(BASE_DIR . 'common/notification-functions.php');

if (!isset($argv[1]) || $argv[1] !== 'run') {
    die('This script can only be run from the command line with the correct parameter.');
}

$db = new mySQLite3(DBFILE);
$db->exec('PRAGMA busy_timeout = 30000;');

$lock = fopen(BASE_DIR . 'writable/email-sender.lock', 'c');
if ($lock === false) {
    throw new RuntimeException('Could not open email sender lock file.');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    log_message('info', 'Email sender already running; skipping this invocation.');
    exit(0);
}

try {
    ensureNotificationSchema($db);
    $result = sendPendingNotificationBatch(
        $db,
        function (string $email, string $subject, string $content): bool {
            return emailSubscriber($email, $subject, $content);
        },
        (int) EMAIL_SEND_BATCH_LIMIT,
        (int) SUBSCRIPTION_EMAIL_DAILY_LIMIT
    );

    if ($result['failed'] > 0) {
        emailAdmin(
            'Failed to send emails',
            'Failed to send ' . $result['failed'] . ' of ' . $result['attempted']
                . ' attempted emails; unsent messages remain queued.'
        );
    }

    log_message(
        'info',
        'Email batch complete: sent ' . $result['sent'] . ', failed ' . $result['failed']
            . ', attempted ' . $result['attempted'] . '.'
    );
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
    $db->close();
}
