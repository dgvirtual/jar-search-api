<?php

namespace App\Commands;

use App\Libraries\JournalImporter;
use App\Libraries\JournalParser;
use App\Libraries\NotificationService;
use App\Libraries\RequestLog;
use App\Models\IndividualModel;
use App\Models\JournalModel;
use App\Models\SettingModel;
use App\Models\SubscriptionModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Reads a Centre of Registers information journal and applies it.
 *
 * Replaces data/scrapjournal.php and data/saveJournalToDb.php. Without
 * arguments the newest journal of the month is processed; `journal <oid>`
 * processes one specific journal.
 *
 * The journal PDF is converted to HTML with `pdftohtml`.
 */
class JarJournal extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:journal';
    protected $description = 'Parses a registry information journal and updates the database.';
    protected $usage       = 'jar:journal [journal <oid>] [report] [sendemail]';

    public function run(array $params)
    {
        $jar       = config('Jar');
        $db        = db_connect();
        $settings  = new SettingModel();
        $parser    = new JournalParser();
        $sendEmail = in_array('sendemail', $params, true);
        $oid       = $this->oidArgument($params);
        $report    = in_array('report', $params, true);

        $this->checkIntegrity();

        if ($oid === null) {
            CLI::write('Getting the journal page from RC');
            $webpage = file_get_contents($jar->registryUrl($jar->journalListPath));

            if ($webpage === false) {
                CLI::error('Failed to fetch the journal list.');

                return EXIT_ERROR;
            }

            if (! preg_match('/<a href="download\.do\?oid=(\d+)" target="_blank">/', $webpage, $matches)) {
                CLI::error('Failed to find the download link.');

                return EXIT_ERROR;
            }

            $oid = $matches[1];

            if ($settings->getSetting('latest_journal') === (string) $oid) {
                CLI::write('The same journal, no need to update.');

                // The journal table may still hold names the harvest did not use
                // yet (the first run after a scrape, or after a name was cleared).
                $this->harvestIndividualNames($report);

                return EXIT_SUCCESS;
            }
        }

        $pdf = file_get_contents($jar->registryUrl($jar->journalDownloadPath) . $oid);

        if ($pdf === false) {
            CLI::error('Failed to download the PDF.');

            return EXIT_ERROR;
        }

        $pdfPath = WRITEPATH . 'content.pdf';
        file_put_contents($pdfPath, $pdf);

        exec('pdftohtml -nodrm ' . escapeshellarg($pdfPath), $output, $returnCode);

        $htmlPath = WRITEPATH . 'contents.html';
        if (! is_file($htmlPath)) {
            CLI::error('pdftohtml did not produce ' . $htmlPath . ' (exit code ' . $returnCode . ').');

            return EXIT_ERROR;
        }

        $html = file_get_contents($htmlPath);

        // 1. Registrations / deregistrations -> persons table.
        $importer = new JournalImporter($db);
        $result   = $importer->applyRegistrations($parser->parseRegistrations($html));

        // The journal is only marked as processed once the person data is in.
        if ($this->oidArgument($params) === null) {
            $settings->updateSetting('latest_journal', (string) $oid, 'string');
        }

        // 2. Public notifications -> journal table + notification queue.
        $journalModel  = new JournalModel();
        $journalModel->ensureSchema();

        $notifications = new NotificationService($db);
        $notifications->ensureSchema();

        $subscriptionModel = new SubscriptionModel();
        $subscriptionModel->ensureSchema();

        $queued = $importer->saveNotifications($parser->parseAll($html), $notifications, $journalModel);

        // 3. Names of individual enterprises: the journal prints the real name,
        //    so those persons do not have to be scraped from the preview page.
        $harvested = $this->harvestIndividualNames($report);

        $this->checkIntegrity();

        if ($report) {
            $totals = $subscriptionModel->verifiedTotals();

            $message = 'Viso įrašų žurnale: ' . $result['total'] . "\r\n"
                . 'Su klaidom, praleista:' . count($result['defective']) . "\r\n"
                . 'Įregistruota:' . count($result['registered']) . "\r\n"
                . 'Išregistruota:' . count($result['unregistered']) . "\r\n"
                . 'Atnaujinta:' . count($result['updated']) . "\r\n"
                . 'Individualių įmonių pavadinimų paimta iš žurnalo: ' . $harvested . "\r\n"
                . "\n=======================\n\n"
                . 'Viso laiškų prenumeratoriams parengta: ' . $queued . "\r\n"
                . 'Prenumeratų skaičius: ' . $totals['subscriptions'] . "\r\n"
                . 'Prenumeratorių skaičius: ' . $totals['subscribers'] . "\r\n"
                . "\n=======================\n\n"
                . (new RequestLog())->todayContents();

            CLI::write($message);

            if ($sendEmail) {
                service('jarMailer')->toAdmin('scrapjournal išvestis', $message);
            }
        }

        // The sender runs only after every database write is finished, so it
        // does not compete for the write lock.
        if ($queued > 0) {
            CLI::write('Queueing ' . $queued . ' notifications for delivery.');
            command('jar:send-emails');
        }

        return EXIT_SUCCESS;
    }

    /**
     * Stores the names of individual enterprises that the journal published,
     * for the persons that are still waiting for a name.
     *
     * @return int number of names stored
     */
    private function harvestIndividualNames(bool $report): int
    {
        $stored = (new IndividualModel())->harvestJournalNames();

        if ($report) {
            CLI::write('Individualių įmonių pavadinimai iš žurnalo: ' . $stored);
        }

        return $stored;
    }

    /**
     * The journal id given after the `journal` argument, if any.
     */
    private function oidArgument(array $params): ?string
    {
        foreach ($params as $index => $value) {
            if ($value === 'journal' && isset($params[$index + 1]) && ctype_digit((string) $params[$index + 1])) {
                return (string) $params[$index + 1];
            }
        }

        return null;
    }

    /**
     * Rebuilds the indexes when the integrity check complains.
     */
    private function checkIntegrity(): void
    {
        $db    = db_connect();
        $check = $db->query('PRAGMA integrity_check')->getRowArray();

        if (($check['integrity_check'] ?? '') === 'ok') {
            return;
        }

        CLI::write('The integrity check failed, rebuilding the indexes.');
        $db->query('REINDEX');
        usleep(200_000);
    }
}
