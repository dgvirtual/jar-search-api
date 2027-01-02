<?php

namespace App\Libraries;

use App\Models\IndividualModel;
use App\Models\SettingModel;

/**
 * One scrape attempt for the name of an individual enterprise.
 *
 * The open data of the registry only carries the legal form name for
 * individual enterprises, so the real name is read from the registry preview
 * page — through the configured proxies, because the registry allows only 100
 * requests per IP address per day.
 *
 * A proxy can fail for reasons that have nothing to do with the registry (a
 * broken endpoint, a 500, a timeout, a captcha wall). Such a failure must not
 * disable the proxy: every available proxy is tried in turn and the harvest
 * only stops when none of them produces a usable page.
 */
class IndividualNameHarvester
{
    public function __construct(
        private readonly SettingModel $settings,
        private readonly IndividualModel $individuals,
        private readonly LegalPersonScraper $scraper
    ) {
    }

    /**
     * Prepares the proxies for a scrape run.
     *
     * The proxy list is rebuilt from the `jar.scrapProxies.*` entries of `.env`
     * every time a scrape run starts, and every proxy starts enabled: a proxy
     * that answered "daily limit" in an earlier run has to be tried again,
     * because the registry limit is per day and the run may well be tomorrow.
     * During the run a proxy is disabled only when the registry says so.
     *
     * @param array<string, string>|null $configured name => proxy URL, defaults to the configuration
     *
     * @return array{synced: int, removed: int}
     */
    public function startRun(?array $configured = null): array
    {
        return $this->settings->resetProxiesTo($configured ?? config('Jar')->scrapProxies);
    }

    /**
     * Tries to harvest the name of the next unresolved person.
     *
     * `result` is one of:
     *  - `stored`    a name (or a "not found" answer) was written to the database
     *  - `no-proxy`  every proxy was disabled during this run, nothing was tried
     *  - `no-target` no person is waiting for a name
     *  - `failed`    a target was picked but no proxy returned a usable page
     *
     * @return array{
     *     result: 'stored'|'no-proxy'|'no-target'|'failed',
     *     person: int|null,
     *     status: string|null,
     *     messages: list<string>,
     *     error: string|null
     * }
     */
    public function scrapeOnce(): array
    {
        $proxies = $this->settings->availableProxies();

        if ($proxies === []) {
            return $this->outcome('no-proxy', null, null, ['Every configured proxy has reached the registry daily limit; nothing can be scraped until the next run.']);
        }

        $target = $this->individuals->nextScrapeTarget();

        if ($target === null) {
            return $this->outcome('no-target', null, null, ['No unresolved individual-enterprise names to scrape.']);
        }

        $personCode   = (int) $target['ja_kodas'];
        $genericNames = array_filter([$target['form_pav_ilgas'] ?? '']);
        $messages     = [];
        $failures     = [];

        foreach ($proxies as $proxy) {
            $response = $this->scraper->request($this->scrapeUrl($proxy['value'], $personCode));

            $problem = $this->scraper->unusableReason($response);

            if ($problem !== null) {
                // The proxy failed, not the registry: leave it enabled and
                // move on, so one broken endpoint cannot stop the harvest.
                $failures[] = $proxy['name'] . ': ' . $problem;
                $messages[] = 'Proxy ' . $proxy['name'] . ' is not usable right now: ' . $problem;

                continue;
            }

            $result = $this->scraper->retrieveName($response['body'], $personCode, $genericNames);

            $status = $result['status'];

            // A liquidated person has no registry preview page any more, so the
            // "no data" answer is final for it: the row is marked and never
            // picked up as a target again. Every other outcome (a name, a
            // generic form name) is stored as the registry gave it.
            if ($status === IndividualModel::STATUS_NOT_FOUND && $target['liquidated']) {
                $status                          = IndividualModel::STATUS_NOT_FOUND_LIQUIDATED;
                $result['data']['tikr_statusas'] = $status;
            }

            if (in_array($status, [
                IndividualModel::STATUS_SUCCESS,
                IndividualModel::STATUS_NOT_FOUND,
                IndividualModel::STATUS_NOT_FOUND_LIQUIDATED,
                'Generic name',
            ], true)) {
                $this->individuals->saveScrapeResult($result['data'], $target['tikr_data'] === null);
                $this->settings->touchSetting($proxy['name']);
                $messages[] = sprintf('Scrape result for %s: %s.', $personCode, $status);

                return $this->outcome('stored', $personCode, $status, $messages);
            }

            if ($result['status'] === 'Limit exceeded') {
                // Here the registry itself says the daily limit of the proxy's
                // IP address is used up, so that proxy is out of this run.
                $this->settings->stopProxy($proxy['name']);
                $failures[] = $proxy['name'] . ': registry daily limit reached';
                $messages[] = 'Proxy ' . $proxy['name'] . ' reached the registry daily limit; disabled for the rest of this run.';

                continue;
            }

            // Any other page (captcha wall, maintenance, changed layout) says
            // nothing about the proxy: try the next one.
            $failures[] = $proxy['name'] . ': unexpected page (' . $result['status'] . ')';
            $messages[] = 'Proxy ' . $proxy['name'] . ' returned an unexpected page (' . $result['status'] . ').';
        }

        return $this->outcome(
            'failed',
            $personCode,
            null,
            $messages,
            sprintf('Could not scrape %s: no proxy returned a usable page (%s).', $personCode, implode('; ', $failures))
        );
    }

    /**
     * URL of a person page as the scraping proxy expects it.
     *
     * The target URL is the value of the `url` parameter of the proxy URL and
     * carries a query string of its own, so it has to be encoded.
     */
    private function scrapeUrl(string $proxyUrl, int $personCode): string
    {
        $config = config('Jar');
        $target = $config->registryUrl($config->scrapPath) . $personCode;

        return $proxyUrl . rawurlencode($target);
    }

    /**
     * @param list<string> $messages
     *
     * @return array{result: 'stored'|'no-proxy'|'no-target'|'failed', person: int|null, status: string|null, messages: list<string>, error: string|null}
     */
    private function outcome(string $result, ?int $person, ?string $status, array $messages, ?string $error = null): array
    {
        return [
            'result'   => $result,
            'person'   => $person,
            'status'   => $status,
            'messages' => $messages,
            'error'    => $error,
        ];
    }
}
