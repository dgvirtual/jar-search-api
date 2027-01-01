<?php

namespace App\Commands;

use App\Models\IndividualModel;
use App\Models\SettingModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Nightly batch harvest of individual enterprise names.
 *
 * Replaces data/scrapit-batch.php: makes at most 200 requests per configured
 * proxy, one every three seconds, and stops early when no names or no
 * unstopped proxies are left.
 */
class JarScrapeBatch extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:scrape-batch';
    protected $description = 'Harvests individual enterprise names until the daily limits are reached.';
    protected $usage       = 'jar:scrape-batch';

    /**
     * Seconds to wait between two scrape requests.
     */
    private const DELAY_SECONDS = 3;

    /**
     * Requests allowed per configured proxy and night.
     */
    private const REQUESTS_PER_PROXY = 200;

    public function run(array $params)
    {
        $lock = fopen(WRITEPATH . 'individual-scraper.lock', 'c');

        if ($lock === false) {
            CLI::error('Unable to open the individual scraper lock file.');

            return EXIT_ERROR;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('An individual scraper batch is already running.');

            return EXIT_SUCCESS;
        }

        try {
            $settings = new SettingModel();
            $model    = new IndividualModel();
            $proxies  = $settings->proxyCount();

            if ($proxies === 0) {
                CLI::error('No individual scraper proxies are configured in the database.');

                return EXIT_ERROR;
            }

            $maxRequests = $proxies * self::REQUESTS_PER_PROXY;
            $completed   = 0;

            CLI::write(sprintf(
                'Starting nightly individual-name harvest: up to %d requests (%d configured proxies).',
                $maxRequests,
                $proxies
            ));

            while ($completed < $maxRequests) {
                $stoppedOn = substr((string) $settings->proxiesStoppedOn(), 0, 10);
                if ($stoppedOn < date('Y-m-d')) {
                    $settings->updateStopProxySettings(false);
                }

                if ($settings->getUnstoppedProxies() === []) {
                    CLI::write('All configured proxies have reached their daily limit.');
                    break;
                }

                if ($model->nextScrapeTarget() === null) {
                    CLI::write('No unresolved individual-enterprise names remain.');
                    break;
                }

                command('jar:scrape');
                $completed++;
                CLI::write(sprintf('Scrape attempt %d/%d finished.', $completed, $maxRequests));

                if ($completed < $maxRequests) {
                    sleep(self::DELAY_SECONDS);
                }
            }

            CLI::write(sprintf('Nightly harvest finished after %d scrape attempts.', $completed));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return EXIT_SUCCESS;
    }
}
