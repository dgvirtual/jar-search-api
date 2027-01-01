<?php

namespace App\Commands;

use App\Libraries\CsvImporter;
use App\Models\SettingModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Imports one open data table of the Centre of Registers.
 *
 * Replaces data/importnew.php. Example:
 *
 *     php spark jar:import persons checkifnew
 *     php spark jar:import persons unreg
 *     php spark jar:import forms
 */
class JarImport extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:import';
    protected $description = 'Imports a registry open data table (persons|forms|statuses|individual).';
    protected $usage       = 'jar:import <table> [unreg] [checkifnew] [sendemail] [testing]';
    protected $arguments   = [
        'table' => 'persons, forms, statuses or individual',
    ];

    /**
     * Flag arguments of the command.
     */
    private const FLAGS = ['unreg', 'checkifnew', 'sendemail', 'testing', 'debug'];

    public function run(array $params)
    {
        $table    = $this->firstTableArgument($params);
        $flags    = array_intersect(self::FLAGS, $params);
        $unreg    = $table === 'persons' && in_array('unreg', $flags, true);
        $postfix  = $unreg ? '_unreg' : '';

        if ($table === null) {
            CLI::error('Please name a table to import: persons|forms|statuses|individual');

            return EXIT_USER_INPUT;
        }

        $db       = db_connect();
        $settings = new SettingModel();

        $this->checkIntegrity();

        // Concurrent readers while the import is writing.
        $db->query('PRAGMA journal_mode = WAL');

        $importer = new CsvImporter($db, $table, $unreg);

        // In testing mode the downloaded file is kept for inspection.
        $downloaded = $importer->download(! in_array('testing', $flags, true));
        $dateInFile = $importer->dateInFile();
        $dateInDb   = $settings->getSetting('data_formed_' . $table . $postfix);

        if (in_array('checkifnew', $flags, true) && ($dateInFile === null || $dateInFile === $dateInDb)) {
            CLI::write('The data in the database is as new as the file, exiting.');

            return EXIT_SUCCESS;
        }

        $tableRefreshed = $importer->refreshTable();
        $fillResult     = ['success' => false, 'message' => 'Table was not refreshed'];

        if ($downloaded && $tableRefreshed) {
            CLI::write("Filling table {$table}");
            $fillResult = $importer->fillTable();
        }

        $settings->updateSetting('data_formed_' . $table . $postfix, $dateInFile, 'string');

        $message = '';
        foreach ($fillResult as $key => $value) {
            $message .= $key . ' ' . (is_scalar($value) ? $value : json_encode($value)) . PHP_EOL;
        }

        CLI::write($message);

        $journalMessage = $this->parseJournals($table);

        if (in_array('sendemail', $flags, true)) {
            service('jarMailer')->toAdmin('Lentelės "' . $table . '" atnaujinimo duomentys', $message . $journalMessage);
        }

        return EXIT_SUCCESS;
    }

    /**
     * Name of the table from the positional arguments.
     */
    private function firstTableArgument(array $params): ?string
    {
        foreach (['persons', 'forms', 'statuses', 'individual'] as $table) {
            if (in_array($table, $params, true)) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Never import into a database whose indexes are broken.
     */
    private function checkIntegrity(): void
    {
        $db      = db_connect();
        $check   = $db->query('PRAGMA integrity_check')->getRowArray();

        if (($check['integrity_check'] ?? '') === 'ok') {
            return;
        }

        CLI::write('The integrity check failed, rebuilding the indexes.');
        $db->query('REINDEX');
        usleep(200_000);
    }

    /**
     * A fresh persons table means new journal entries to look at.
     */
    private function parseJournals(string $table): string
    {
        if ($table !== 'persons') {
            return '';
        }

        $jar      = config('Jar');
        $response = file_get_contents($jar->registryUrl($jar->journalListPath));

        if ($response === false) {
            return PHP_EOL . 'Could not fetch the journal list.' . PHP_EOL;
        }

        $lines = [];
        foreach ((new \App\Libraries\JournalParser())->journalList($response) as $oid => $date) {
            CLI::write('Scraping journal entry ' . $date);
            $lines[] = 'Scrapped Journal of ' . $date;
            command('jar:journal journal ' . $oid);
        }

        return PHP_EOL . 'Journal entries:' . PHP_EOL . implode(PHP_EOL, $lines);
    }
}
