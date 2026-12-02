<?php

require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'data/data-functions.php');

$csvFile = BASE_DIR . 'writable/individual.csv';
if (!is_file($csvFile) || !is_readable($csvFile)) {
    http_response_code(404);
    exit('Individual data file not found.');
}

downloadCsv($csvFile, 'individual');
