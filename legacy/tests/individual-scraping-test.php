<?php

require_once(__DIR__ . '/../data/data-functions.php');

function assertIndividualScrapingTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$html = '<table width="100%"><tbody><tr><td>Juridinis asmuo: '
    . '<b>Adam Myszkier individuali įmonė &quot;AMKOLIS&quot;</b>, '
    . 'kodas <b>111485050</b></td></tr></tbody></table>';
$result = retrieveInfo($html, 111485050);

assertIndividualScrapingTest($result['status'] === 'Success', 'Expected the registered name to be extracted.');
assertIndividualScrapingTest(
    $result['data']['ja_pavadinimas'] === 'Adam Myszkier individuali įmonė "AMKOLIS"',
    'Expected HTML entities to be decoded in the extracted name.'
);

$genericResult = retrieveInfo(
    '<td>Juridinis asmuo: <b>Individuali įmonė</b>, kodas <b>111485050</b></td>',
    111485050
);
assertIndividualScrapingTest($genericResult['status'] === 'Generic name', 'Generic legal-form labels must remain unresolved.');

$formGenericResult = retrieveInfo(
    '<td>Juridinis asmuo: <b>Custom generic form</b>, kodas <b>111485050</b></td>',
    111485050,
    ['Custom generic form']
);
assertIndividualScrapingTest($formGenericResult['status'] === 'Generic name', 'Imported generic form labels must remain unresolved.');

$notFoundResult = retrieveInfo('Rezultatų nerasta', 111485050);
assertIndividualScrapingTest($notFoundResult['data']['ja_pavadinimas'] === null, 'Missing results should have a null name.');

$newNotFoundResult = retrieveInfo('<div class="klaida">Įrašų nerasta</div>', 121192747);
assertIndividualScrapingTest($newNotFoundResult['status'] === 'Not found', 'The current not-found page text must be recognized.');
