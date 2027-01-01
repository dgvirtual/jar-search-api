<?php

namespace App\Commands;

use App\Libraries\CsvImporter;
use App\Models\SettingModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * First run: creates the database and imports the open data.
 *
 * Replaces data/initialize-db.php of the plain-PHP version. The progress of
 * the individual steps is stored in the settings table, where the import page
 * polls it.
 */
class JarInit extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:init';
    protected $description = 'Creates the database and imports the registry open data.';
    protected $usage       = 'jar:init';

    /**
     * Tables in import order with the progress range of each step.
     */
    private const TABLES = [
        ['8|52|persons'],
        ['52|89|persons unreg'],
        ['89|91|statuses'],
        ['91|93|forms'],
    ];

    public function run(array $params)
    {
        $db       = db_connect();
        $settings = new SettingModel();

        $db->query('CREATE TABLE IF NOT EXISTS settings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            value TEXT,
            type TEXT,
            date TEXT
        )');

        if ($settings->getSetting('today_proxy_first') !== null) {
            CLI::write('The database is already initialised.');

            return EXIT_SUCCESS;
        }

        $this->seedSettings($settings, $db);
        $db->query('PRAGMA journal_mode = WAL');

        $settings->saveProgress('6', '8', 'Kuriama lentelė „settings“, ji užpildoma duomenimis...');

        foreach (self::TABLES as [$step]) {
            [$progress, $next, $tableSpec] = explode('|', $step);
            $parts        = explode(' ', $tableSpec);
            $table        = $parts[0];
            $unregistered = isset($parts[1]);

            $settings->saveProgress(
                $progress,
                $next,
                'Atsisiunčiamas duomenų failas ir jo duomenimis užpildoma lentelė „' . $table . '“ '
                    . ($unregistered ? '(išregistruotų JA duomenys)' : '')
            );

            // Only import into tables that do not exist yet, plus the
            // deregistered persons which share the persons table.
            if (! $db->tableExists($table) || $unregistered) {
                $importer = new CsvImporter($db, $table, $unregistered);
                $importer->download();

                if ($importer->refreshTable()) {
                    $result = $importer->fillTable();
                    CLI::write($table . ($unregistered ? ' (unregistered)' : '') . ': '
                        . ($result['rows_inserted'] ?? 0) . ' rows');
                }
            }
        }

        $settings->saveProgress('96', '100', 'Individualių įmonių pavadinimai bus atnaujinami pagal tvarkaraštį');
        $settings->saveProgress('100', '100', 'Duomenų importavimas baigtas');

        CLI::write('Data import done.');

        return EXIT_SUCCESS;
    }

    /**
     * Creates the settings rows of a fresh database.
     */
    private function seedSettings(SettingModel $settings, $db): void
    {
        $initial = [
            'data_formed_persons'       => '2024-06',
            'data_formed_persons_unreg' => '2024-06',
            'data_formed_statuses'      => '2024-06',
            'data_formed_forms'         => '2024-06',
            'individual_last_update'    => '2024-06',
            'today_proxy_first'         => 'true',
            'import_progress'           => '0|3|Pradedamas duomenų importavimas',
        ];

        foreach ($initial as $name => $value) {
            $settings->createSetting($name, $value);
        }

        // Every configured scraping proxy gets a value (its URL) and a
        // "stopped today" flag next to it.
        foreach (config('Jar')->scrapProxies as $name => $url) {
            $settings->createSetting($name, $url);
            $settings->createSetting('stop_' . $name, 'false');
            $db->query(
                'UPDATE settings SET date = ? WHERE name = ?',
                [date('Y-m-d', strtotime('-1 day')), 'stop_' . $name]
            );
        }

        $settings->saveProgress('3', '6', 'Kuriama duomenų bazė ...');
    }
}
