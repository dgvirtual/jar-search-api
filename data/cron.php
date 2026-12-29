<?php

require_once(__DIR__ . '/../config.php');

$lockFile = BASE_DIR . 'writable/cron.lock';
$lock = fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Another cron run is active\n";
    exit(0);
}

$hour = (int) date('G');
$weekday = (int) date('N');
$dayOfMonth = (int) date('j');
$jobs = [];

if ($hour === 4 && $dayOfMonth === 1) {
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/prune-db.php'), 'database-maintenance'];
}

if ($hour === 0 && $weekday >= 1 && $weekday <= 5) {
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/importnew.php') . ' checkifnew persons', 'persons'];
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/importnew.php') . ' checkifnew persons unreg', 'persons-unregistered'];
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/importnew.php') . ' checkifnew forms', 'forms'];
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/importnew.php') . ' checkifnew statuses', 'statuses'];
}

if ($hour >= 9 && $hour <= 14) {
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/scrapjournal.php') . ' report sendemail', 'journal'];
}

$jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/scrapit.php'), 'individual-scraper'];

if ($hour === 23) {
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/scrapit.php') . ' update', 'individual-update'];
    $jobs[] = ['php ' . escapeshellarg(BASE_DIR . 'data/scrapit.php') . ' report sendemail', 'daily-report'];
}

foreach ($jobs as [$command, $name]) {
    log_message('info', 'Cron job starting: ' . $name);
    exec($command . ' >> ' . escapeshellarg(BASE_DIR . 'writable/cron.log') . ' 2>&1');
    log_message('info', 'Cron job finished: ' . $name);
}

flock($lock, LOCK_UN);
fclose($lock);
