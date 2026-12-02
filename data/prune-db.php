<?php

require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'common/classes.php');

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!is_file(DBFILE)) {
    fwrite(STDERR, 'Database file does not exist: ' . DBFILE . PHP_EOL);
    exit(1);
}

$db = new mySQLite3(DBFILE);
$db->exec('PRAGMA busy_timeout = 30000;');
$transactionStarted = false;

try {
    $cutoffs = [
        'journal' => [
            'column' => 'created_at',
            'cutoff' => date('Y-m-d H:i:s', strtotime('-30 days')),
            'condition' => 'created_at < :cutoff',
        ],
        'notifications' => [
            'column' => 'sent_at',
            'cutoff' => date('Y-m-d H:i:s', strtotime('-365 days')),
            'condition' => 'sent_at IS NOT NULL AND sent_at < :cutoff',
        ],
    ];

    foreach ($cutoffs as $table => $retention) {
        if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'") === null) {
            echo "Skipping missing table: {$table}" . PHP_EOL;
            continue;
        }

        $columns = [];
        $columnResult = $db->query('PRAGMA table_info("' . $table . '")');
        if ($columnResult === false) {
            throw new RuntimeException('Could not inspect table ' . $table . ': ' . $db->lastErrorMsg());
        }
        while ($column = $columnResult->fetchArray(SQLITE3_ASSOC)) {
            $columns[$column['name']] = true;
        }
        if (!isset($columns[$retention['column']])) {
            throw new RuntimeException("Table {$table} is missing required column {$retention['column']}");
        }
    }

    if (!$db->exec('BEGIN IMMEDIATE')) {
        throw new RuntimeException('Could not start pruning transaction: ' . $db->lastErrorMsg());
    }
    $transactionStarted = true;

    foreach ($cutoffs as $table => $retention) {
        if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'") === null) {
            continue;
        }

        $statement = $db->prepare('DELETE FROM "' . $table . '" WHERE ' . $retention['condition']);
        if ($statement === false) {
            throw new RuntimeException('Could not prepare pruning query for ' . $table . ': ' . $db->lastErrorMsg());
        }
        $statement->bindValue(':cutoff', $retention['cutoff'], SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            throw new RuntimeException('Could not prune ' . $table . ': ' . $db->lastErrorMsg());
        }
        $result->finalize();
        echo 'Pruned ' . $db->changes() . ' rows from ' . $table . PHP_EOL;
    }

    if (!$db->exec('COMMIT')) {
        throw new RuntimeException('Could not commit pruning transaction: ' . $db->lastErrorMsg());
    }
    $transactionStarted = false;

    if (!$db->exec('VACUUM')) {
        throw new RuntimeException('Could not reclaim unused database pages: ' . $db->lastErrorMsg());
    }
    echo 'Database vacuum completed' . PHP_EOL;
} catch (Throwable $error) {
    if ($transactionStarted) {
        $db->exec('ROLLBACK');
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    $db->close();
    exit(1);
}

$db->close();
