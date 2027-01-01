<?php

namespace App\Commands;

use App\Libraries\LegalPersonScraper;
use App\Libraries\RequestLog;
use App\Models\IndividualModel;
use App\Models\SettingModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Harvests the real names of individual enterprises.
 *
 * Replaces data/scrapit.php. Run by the nightly batch command (or by the cron
 * dispatcher) either without arguments (one scrape) or with one of:
 *
 *     update [ifnewmonth|forcetotal] [sendemail]  copy harvested names to persons
 *     report [sendemail]                          show the statistics
 *     export                                      write writable/individual.csv
 */
class JarScrape extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:scrape';
    protected $description = 'Scrapes individual enterprise names or reports on the harvest.';
    protected $usage       = 'jar:scrape [update|report|export] [ifnewmonth] [forcetotal] [sendemail]';

    public function run(array $params)
    {
        $db       = db_connect();
        $settings = new SettingModel();
        $sendMail = in_array('sendemail', $params, true);

        if (in_array('update', $params, true)) {
            return $this->update($params, $sendMail);
        }

        if (in_array('report', $params, true)) {
            return $this->report($sendMail);
        }

        if (in_array('export', $params, true)) {
            $rows = (new IndividualModel())->exportToCsv(WRITEPATH . 'individual.csv');
            CLI::write("Exported {$rows} rows to writable/individual.csv");

            return EXIT_SUCCESS;
        }

        return $this->scrapeOne();
    }

    /**
     * Copies the harvested names into the persons table.
     */
    private function update(array $params, bool $sendMail): int
    {
        $settings = new SettingModel();
        $model    = new IndividualModel();
        $total    = in_array('forcetotal', $params, true);
        $message  = '';

        if (in_array('ifnewmonth', $params, true)) {
            $message .= "Tikrinama, ar reikia daryti kasmėnesinį individualių įmonių ir komanditinių ūkinių bendrijų pavadinimų atnaujinimą...\n";
            $lastUpdate = $settings->getSetting('individual_last_update');
            $lastImport = $settings->getSetting('data_formed_persons');

            if ($lastUpdate >= $lastImport) {
                $message .= "Nereikia pilno atnaujinimo. Vykdymas nutraukiamas\n";

                if ($sendMail) {
                    service('jarMailer')->toAdmin('scrapit išvestis', $message);
                }

                return EXIT_SUCCESS;
            }

            $total = true;
        } else {
            $message .= "Bus vykdomas kasdieninis ind. įmonių ir kom. ūk. bendrijų pavadinimų atnaujinimas vakar surinktais duomenimis...\n";
        }

        if (in_array('forcetotal', $params, true)) {
            $message .= "Vykdomas veiksmas – pilnas individualių įmonių ir komanditinių ūkinių bendrijų pavadinimų atnaujinimas neatsižvelgiant į status quo...\n";
        }

        $stats = $model->counts();

        $purged = $total ? $model->purgeChangedLegalForms() : null;
        $updated = $model->updatePersons($total);

        $settings->updateSetting('individual_last_update', date('Y-m-d'), 'string');

        if ($purged !== null) {
            $message .= 'Pašalinta pavadinimų iš individualių įmonių ir komanditinių ūkinių bendrijų sąrašo pasikeitus teisinei formai: ' . $purged . "\n";
        }

        $message .= 'Viso individualių įmonių / komanditinių ūkinių bendrijų nesutvarkytais pavadinimais: ' . $stats['targetRecords'] . "\n";
        $message .= 'Gauta pavadinimų iš viso: ' . $stats['totalRecords'] . "\n";
        $message .= 'Šiandien atnaujinta pavadinimų: ' . $updated . "\n\n=======================\n\n";
        $message .= (new RequestLog())->todayContents();

        CLI::write($message);

        if ($sendMail) {
            service('jarMailer')->toAdmin('scrapit išvestis', $message);
        }

        return EXIT_SUCCESS;
    }

    /**
     * Prints (and optionally mails) the harvest statistics.
     */
    private function report(bool $sendMail): int
    {
        $stats   = (new IndividualModel())->counts();
        $message = 'Viso individualių įmonių ir komanditinių ūkinių bendrijų nesutvarkytais pavadinimais: ' . $stats['targetRecords'] . "\r\n"
            . 'Gautų (sutvarkytų) pavadinimų iš viso: ' . $stats['totalRecords'] . "\r\n"
            . 'Gautų (sutvarkytų) pavadinimų šiandien: ' . $stats['recordsToday'] . "\r\n"
            . "\n=======================\n\n"
            . (new RequestLog())->todayContents();

        CLI::write($message);

        if ($sendMail) {
            service('jarMailer')->toAdmin('scrapit išvestis', $message);
        }

        return EXIT_SUCCESS;
    }

    /**
     * Fetches the registry preview page of one person and stores the name.
     */
    private function scrapeOne(): int
    {
        $settings = new SettingModel();
        $model    = new IndividualModel();

        // Stopped proxies are re-enabled once a new day has started.
        $stoppedOn = substr((string) $settings->proxiesStoppedOn(), 0, 10);
        if ($stoppedOn < date('Y-m-d')) {
            $settings->updateStopProxySettings(false);
        }

        $proxies = $settings->getUnstoppedProxies();
        $proxy   = $settings->getRandomProxy($proxies);

        if ($proxy === null) {
            return EXIT_SUCCESS;
        }

        $target = $model->nextScrapeTarget();

        if ($target === null) {
            CLI::write('No unresolved individual-enterprise names to scrape.');

            return EXIT_SUCCESS;
        }

        $url = $proxy['value'] . config('Jar')->registryUrl(config('Jar')->scrapPath) . $target['ja_kodas'];

        try {
            $content = (new LegalPersonScraper())->fetch($url);
        } catch (Throwable $exception) {
            $settings->updateSetting('stop_' . $proxy['name'], true, 'bool');
            CLI::error("Scrape failed with proxy {$proxy['name']}: " . $exception->getMessage() . ' Proxy disabled for today.');

            return EXIT_SUCCESS;
        }

        $genericNames = array_filter([$target['form_pav_ilgas'] ?? '']);
        $result       = (new LegalPersonScraper())->retrieveName($content, (int) $target['ja_kodas'], $genericNames);

        CLI::write(sprintf('Scrape result for %s: %s.', $target['ja_kodas'], $result['status']));

        if (in_array($result['status'], ['Success', 'Not found', 'Generic name'], true)) {
            $model->saveScrapeResult($result['data'], $target['tikr_data'] === null);
            $settings->touchSetting($proxy['name']);
        } elseif (in_array($result['status'], ['Limit exceeded', 'Repeat'], true)) {
            // This proxy is throttled: do not use it again today.
            $settings->updateSetting('stop_' . $proxy['name'], true, 'bool');
        }

        return EXIT_SUCCESS;
    }
}
