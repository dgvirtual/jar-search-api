<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Settings of the legal persons search application.
 *
 * Every property can be overridden from `.env` using the `jar.` prefix,
 * for example `jar.adminEmail = 'me@example.com'` or
 * `jar.scrapProxies.proxy_home = 'https://example.com/getfile.php?...'`.
 *
 * Registry endpoints (constants in the old plain-PHP version) are kept
 * here as well so that no part of the application has to hard code them.
 */
class Jar extends BaseConfig
{
    /**
     * Prefix used by the proxy keys in `.env`.
     */
    private const PROXY_ENV_PREFIX = 'jar.scrapProxies.';

    /**
     * Admin e-mail address that receives cron reports and error notices.
     */
    public string $adminEmail = 'you@example.com';

    /**
     * Sender used in the `From:` header of all outgoing mail.
     */
    public string $fromEmail = 'Juridinių asmenų paieška <jar@example.com>';

    /**
     * Shared secret of the getfile.php scraping proxy endpoint.
     */
    public string $proxyApiKey = 'SomeVerySecretKEy';

    /**
     * Proxies used to read person data from the Centre of Registers.
     *
     * The `BASE_URL` and `PROXY_API_KEY` placeholders in a value are
     * replaced by the configured application URL and proxy key.
     *
     * @var array<string, string>
     */
    public array $scrapProxies = [
        'proxy_here' => 'BASE_URLgetfile.php?apikey=PROXY_API_KEY&url=',
    ];

    /**
     * Comma separated list of e-mail addresses without subscription limits.
     */
    public string $subscriptionsUnlimited = '';

    /**
     * How many verified subscriptions a single address may hold.
     */
    public int $subscriptionLimit = 10;

    /**
     * How many separate person alerts one recipient gets per day before
     * the rest is collected into a digest.
     */
    public int $subscriptionEmailDailyLimit = 5;

    /**
     * How many messages a single email sender run may send.
     */
    public int $emailSendBatchLimit = 5;

    /**
     * Optional SQLite3 extension binaries. Empty string disables them.
     */
    public string $sqliteIcuExt = '';

    public string $sqlitePcreExt = '';

    /**
     * How many rows a search request may return at most.
     */
    public int $maxSearchLimit = 100;

    /**
     * Default number of rows in a search response.
     */
    public int $defaultSearchLimit = 100;

    /**
     * Base URL of the Centre of Registers website.
     */
    public string $registryWeb = 'https://www.registrucentras.lt/';

    /**
     * Paths below the registry website.
     */
    public string $scrapPath = 'jar/p/dok.php?kod=';

    public string $journalListPath = 'jar/infleid/publications.do';

    public string $journalDownloadPath = 'jar/infleid/download.do?oid=';

    public string $openDataPersonsPath = 'aduomenys/?byla=JAR_IREGISTRUOTI.csv';

    public string $openDataPersonsUnregPath = 'aduomenys/?byla=JAR_ISREGISTRUOTI.csv';

    public string $openDataFormsPath = 'aduomenys/?byla=JAR_TEI_FORM_KLASIFIKATORIUS.csv';

    public string $openDataStatusesPath = 'aduomenys/?byla=JAR_TEI_STATUSU_KLASIFIKATORIUS.csv';

    /**
     * Full URL of the individual-enterprises CSV export. When left empty the
     * local download-individual.php endpoint of this application is used.
     */
    public string $openDataIndividualUrl = '';

    /**
     * Legal forms whose persons do not show their own name in the registry
     * (individual enterprises, partnerships and their branches).
     */
    public string $codesWithHiddenNames = '210, 211, 212, 220, 221, 222, 810, 811, 812';

    /**
     * Legal status code of deregistered persons.
     */
    public string $deregisteredStatusCode = '10';

    /**
     * How many days journal entries and sent notifications are retained.
     */
    public int $journalRetentionDays = 30;

    public int $notificationRetentionDays = 365;

    public function __construct()
    {
        parent::__construct();

        $this->scrapProxies = $this->resolveScrapProxies();
        $this->scrapProxies = $this->replaceProxyPlaceholders($this->scrapProxies);
    }

    /**
     * E-mail addresses that are exempt from the subscription limit.
     *
     * @return list<string>
     */
    public function unlimitedEmails(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->subscriptionsUnlimited))));
    }

    /**
     * Legal form codes whose persons hide their name behind the form name.
     *
     * @return list<string>
     */
    public function codesWithHiddenNames(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->codesWithHiddenNames))));
    }

    /**
     * Absolute URL of a path on the Centre of Registers website.
     */
    public function registryUrl(string $path): string
    {
        return $this->registryWeb . $path;
    }

    /**
     * Absolute URL of the open data CSV of a table.
     *
     * @param string $table persons|forms|statuses|individual
     */
    public function openDataUrl(string $table, bool $unregistered = false): string
    {
        if ($table === 'individual') {
            return $this->individualCsvUrl();
        }

        return $this->registryUrl($unregistered && $table === 'persons'
            ? $this->openDataPersonsUnregPath
            : $this->{'openData' . ucfirst($table) . 'Path'});
    }

    /**
     * Absolute URL of the individual enterprises CSV download.
     */
    public function individualCsvUrl(): string
    {
        if ($this->openDataIndividualUrl !== '') {
            return $this->openDataIndividualUrl;
        }

        return rtrim(config('App')->baseURL, '/') . '/download-individual.php';
    }

    /**
     * Returns the proxy map, taking every `jar.scrapProxies.*` variable from
     * the environment into account (the map in the class only holds defaults,
     * so new proxies cannot be added by env alone).
     *
     * @return array<string, string>
     */
    private function resolveScrapProxies(): array
    {
        $proxies = [];

        foreach ([$_ENV, $_SERVER] as $source) {
            foreach ($source as $key => $value) {
                if (! is_string($key) || ! str_starts_with($key, self::PROXY_ENV_PREFIX) || ! is_string($value)) {
                    continue;
                }

                $proxies[substr($key, strlen(self::PROXY_ENV_PREFIX))] = $value;
            }
        }

        return $proxies === [] ? $this->scrapProxies : $proxies;
    }

    /**
     * Replaces the BASE_URL / PROXY_API_KEY placeholders in proxy URLs.
     *
     * @param array<string, string> $proxies
     *
     * @return array<string, string>
     */
    private function replaceProxyPlaceholders(array $proxies): array
    {
        $baseUrl = rtrim(config('App')->baseURL, '/') . '/';

        foreach ($proxies as $name => $url) {
            $proxies[$name] = str_replace(
                ['BASE_URL', 'PROXY_API_KEY'],
                [$baseUrl, $this->proxyApiKey],
                $url
            );
        }

        return $proxies;
    }
}
