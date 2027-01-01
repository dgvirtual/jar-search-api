<?php

if (count(get_included_files()) == 1) {
    die('This file is not meant to be accessed directly.');
}


if (!isset($db)) {
    $db = new mySQLite3(DBFILE);
}
ensureSubscriptionSchema($db);
require_once(BASE_DIR . 'common/notification-functions.php');
ensureNotificationSchema($db);

// input html
$html = file_get_contents(BASE_DIR . 'writable/contents.html');

// Parse the HTML and get the entities
$entities = parseAllJournal($html);

log_message('info', 'Updating the journal table with ' . count($entities) . ' entries');

foreach ($entities as $entity) {

    // Prepare the insert query
    $query = $db->prepare('
        INSERT INTO journal (ja_kodas, ja_pavadinimas, content, section, journal_no, created_at)
        VALUES (:ja_kodas, :ja_pavadinimas, :content, :section, :journal_no, :created_at)
    ');


    // Bind values to the placeholders
    $query->bindValue(':ja_kodas', $entity['ja_kodas'], SQLITE3_INTEGER);
    $query->bindValue(':ja_pavadinimas', $entity['ja_pavadinimas'], SQLITE3_TEXT);
    $query->bindValue(':content', $entity['content'], SQLITE3_TEXT);
    $query->bindValue(':section', $entity['section'], SQLITE3_TEXT);
    $query->bindValue(':journal_no', $entity['journal_no'], SQLITE3_TEXT);
    $query->bindValue(':created_at', date('Y-m-d H:i:s'), SQLITE3_TEXT);

    // Execute the insert query
    $result = $query->execute();
}

log_message('info', 'Retrieving today\'s journal entries');
$journalQuery = $db->prepare('SELECT * FROM journal WHERE created_at LIKE :created_at');
$journalQuery->bindValue(':created_at', date('Y-m-d') . ' %', SQLITE3_TEXT);
$journalResults = $journalQuery->execute();
if (!$journalResults) {
    throw new RuntimeException('Could not retrieve journal entries: ' . $db->lastErrorMsg());
}
$journalEntries = [];
while ($journalEntry = $journalResults->fetchArray(SQLITE3_ASSOC)) {
    $journalEntries[] = $journalEntry;
}

log_message('info', 'Start filling notifications table');
$countEmailsToBeSent = queueJournalNotifications($db, $journalEntries);

//count subscriptions
$verifiedCountQuery = $db->query('SELECT COUNT(*) AS verified_count FROM subscriptions WHERE verified = 1');
$verifiedCountResult = $verifiedCountQuery->fetchArray(SQLITE3_ASSOC);
$verifiedSubscriptionCount = $verifiedCountResult['verified_count'];

//count subscribers
$subscriberCountQuery = $db->query('SELECT COUNT(DISTINCT email) AS subscriber_count FROM subscriptions WHERE verified = 1');
$subscriberCountResult = $subscriberCountQuery->fetchArray(SQLITE3_ASSOC);
$subscriberCount = $subscriberCountResult['subscriber_count'];

// NOTE: the email sending process is NOT started here. The caller
// (scrapjournal.php) starts it only after it has completely finished writing to
// the database (including the REINDEX inside checkAndReindex()). Starting it here
// made the sender compete for the database write lock, so its
// "UPDATE notifications SET sent_at = ..." statements failed and the same
// notifications were sent again on every subsequent run.
// The caller uses $countEmailsToBeSent (still defined below) to decide whether to
// start the sender.
