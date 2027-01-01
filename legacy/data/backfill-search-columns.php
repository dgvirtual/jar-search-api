<?php
/**
 * One-off migration: add the folded search columns (*_lc) to an existing
 * persons table and fill them.
 *
 * Databases rebuilt by data/importnew.php already contain these columns, so
 * this script only matters for a database that was created before the change.
 * It is safe to run more than once: missing columns/indexes are added and only
 * rows with an empty folded value are rewritten.
 *
 * Usage: php data/backfill-search-columns.php
 */

require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'common/classes.php');

$db = new mySQLite3(DBFILE);
$db->enableExceptions(true);

if (!$db->tableExists('persons')) {
    fwrite(STDERR, "persons table not found in " . DBFILE . "\n");
    exit(1);
}

$columns = [];
$result = $db->query('PRAGMA table_info(persons)');
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $columns[$row['name']] = true;
}

foreach (['ja_pavadinimas_lc', 'adresas_norm'] as $column) {
    if (!isset($columns[$column])) {
        $db->exec("ALTER TABLE persons ADD COLUMN {$column} TEXT");
        echo "added column {$column}\n";
    }
}

$indexes = [
    'idx_persons_stat' => 'stat_kodas',
    'idx_persons_form' => 'form_kodas',
    'idx_persons_ja_reg' => 'ja_reg_data',
    'idx_persons_isreg' => 'isreg_data',
];
foreach ($indexes as $name => $column) {
    $db->exec("CREATE INDEX IF NOT EXISTS {$name} ON persons({$column})");
}
echo "indexes ensured\n";

$startedAt = microtime(true);
$batchSize = 5000;
$updated = 0;

do {
    $rows = [];
    $result = $db->query(
        "SELECT ja_kodas, ja_pavadinimas, adresas FROM persons
         WHERE ja_pavadinimas_lc IS NULL OR adresas_norm IS NULL
         LIMIT {$batchSize}"
    );
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $rows[] = $row;
    }

    if (!$rows) {
        break;
    }

    $db->exec('BEGIN IMMEDIATE');
    $stmt = $db->prepare('UPDATE persons SET ja_pavadinimas_lc = :p, adresas_norm = :a WHERE ja_kodas = :k');
    foreach ($rows as $row) {
        $stmt->bindValue(':p', search_fold($row['ja_pavadinimas']) ?? '', SQLITE3_TEXT);
        $stmt->bindValue(':a', search_normalize_stored($row['adresas']), SQLITE3_TEXT);
        $stmt->bindValue(':k', $row['ja_kodas'], SQLITE3_INTEGER);
        $stmt->execute();
        $stmt->reset();
    }
    $db->exec('COMMIT');

    $updated += count($rows);
    echo sprintf("folded %d rows (%.1f s)\n", $updated, microtime(true) - $startedAt);
} while (true);

$db->exec('PRAGMA optimize');
printf("done: %d rows folded in %.1f s\n", $updated, microtime(true) - $startedAt);
$db->close();
