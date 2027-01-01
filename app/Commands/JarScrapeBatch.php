<?php

namespace App\Commands;

use App\Libraries\IndividualNameHarvester;
use App\Libraries\LegalPersonScraper;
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
    protected $usage       = 'jar:scrape-batch [--max N]';

    /**
     * Seconds to wait between two scrape requests.
     */
    private const DELAY_SECONDS = 3;

    /**
     * Requests allowed per configured proxy and night.
     */
    private const REQUESTS_PER_PROXY = 200;

    /**
     * How many attempts in a row may fail before the batch gives up.
     */
    private const MAX_CONSECUTIVE_FAILURES = 3;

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
            $settings  = new SettingModel();
            $harvester = new IndividualNameHarvester($settings, new IndividualModel(), new LegalPersonScraper());

            // The list is what `jar.scrapProxies.*` says right now, and every
            // proxy starts enabled; the run disables a proxy only when the
            // registry answers that its daily limit is reached.
            $prepared = $harvester->startRun();
            $proxies  = $prepared['synced'];

            if ($proxies === 0) {
                CLI::error('No scraping proxies are configured (jar.scrapProxies.* in .env).');

                return EXIT_ERROR;
            }

            $maxRequests = $proxies * self::REQUESTS_PER_PROXY;
            $completed   = 0;
            $failures    = 0;

            // --max N caps the number of requests, which is handy for a manual
            // test run without waiting for the whole night.
            $maxOption = $this->intOption($params, 'max');
            if ($maxOption !== null) {
                $maxRequests = min($maxRequests, max(1, $maxOption));
            }

            CLI::write(sprintf(
                'Starting nightly individual-name harvest: up to %d requests (%d configured proxies, all enabled).',
                $maxRequests,
                $proxies
            ));

            while ($completed < $maxRequests) {
                $outcome = $harvester->scrapeOnce();

                foreach ($outcome['messages'] as $message) {
                    CLI::write($message);
                }

                // Nothing to do: no proxy left for today or no person waiting.
                if (in_array($outcome['result'], ['no-proxy', 'no-target'], true)) {
                    break;
                }

                if ($outcome['result'] === 'failed') {
                    $failures++;

                    // When even the proxies together cannot get a page, the
                    // registry is down or blocking us: do not hammer it.
                    if ($failures >= self::MAX_CONSECUTIVE_FAILURES) {
                        CLI::error(sprintf(
                            'Stopping the harvest: %d attempts in a row produced no page.',
                            $failures
                        ));
                        break;
                    }
                } else {
                    $failures = 0;
                }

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

    /**
     * Reads an integer option, given either as `--max 4` (the way the
     * framework parses options) or as `--max=4` (the way people type it).
     *
     * @param array<int|string, string|null> $params
     */
    private function intOption(array $params, string $name): ?int
    {
        $value = $params[$name] ?? null;

        if ($value === null) {
            foreach ($params as $key => $candidate) {
                if (is_string($key) && str_starts_with($key, $name . '=')) {
                    $value = substr($key, strlen($name) + 1);
                    break;
                }
            }
        }

        return $value !== null && ctype_digit((string) $value) ? (int) $value : null;
    }
}
