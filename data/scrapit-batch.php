<?php

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script can only be run from the command line.\n");
    exit(1);
}

require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'common/classes.php');

$lock = fopen(BASE_DIR . 'writable/individual-scraper.lock', 'c');
if ($lock === false) {
    throw new RuntimeException('Unable to open the individual scraper lock file.');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "An individual scraper batch is already running.\n";
    fclose($lock);
    exit(0);
}

try {
    $db = new mySQLite3(DBFILE);
    $proxyCount = (int) $db->querySingle(
        "SELECT COUNT(*) FROM settings
         WHERE name GLOB 'proxy_*' AND name NOT GLOB 'stop_proxy_*'"
    );
    $db->close();

    if ($proxyCount === 0) {
        throw new RuntimeException('No individual scraper proxies are configured in the database.');
    }

    $maxRequests = $proxyCount * 200;
    $completed = 0;
    echo sprintf(
        "Starting nightly individual-name harvest: up to %d requests (%d configured proxies).\n",
        $maxRequests,
        $proxyCount
    );

    while ($completed < $maxRequests) {
        $db = new mySQLite3(DBFILE);
        $stoppedOn = substr((string) $db->proxiesStoppedOn(), 0, 10);
        if ($stoppedOn < date('Y-m-d')) {
            $db->updateStopProxySettings(false);
        }

        if (count($db->getUnstoppedProxies()) === 0) {
            $db->close();
            echo "All configured proxies have reached their daily limit.\n";
            break;
        }

        if (empty($db->getOldestIndividualEntry())) {
            $db->close();
            echo "No unresolved individual-enterprise names remain.\n";
            break;
        }
        $db->close();

        $output = [];
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_DIR . 'data/scrapit.php');
        exec($command . ' 2>&1', $output, $exitCode);
        $completed++;

        foreach ($output as $line) {
            echo $line . PHP_EOL;
        }
        echo sprintf("Scrape attempt %d/%d finished.\n", $completed, $maxRequests);

        if ($exitCode !== 0) {
            fwrite(STDERR, "scrapit.php exited with status {$exitCode}; continuing with the remaining proxies.\n");
        }

        if ($completed < $maxRequests) {
            sleep(3);
        }
    }

    echo sprintf("Nightly harvest finished after %d scrape attempts.\n", $completed);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
