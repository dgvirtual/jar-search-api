<?php

namespace App\Commands;

use App\Models\SettingModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Lists and maintains the scraping proxies stored in the settings table.
 *
 * The proxies the scraper uses live in the `settings` table (it needs the
 * per-day "stopped" flag next to every proxy), while their URLs are configured
 * in `.env` as `jar.scrapProxies.proxy_<name>`. This command shows both and
 * copies the configured list into the database:
 *
 *     php spark jar:proxies                list the proxies in the database
 *     php spark jar:proxies sync           add/update the proxies from .env
 *     php spark jar:proxies sync --prune   ... and drop the ones no longer configured
 */
class JarProxies extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:proxies';
    protected $description = 'Lists or syncs the scraping proxies of the settings table.';
    protected $usage       = 'jar:proxies [sync] [--prune]';

    public function run(array $params)
    {
        $settings   = new SettingModel();
        $configured = config('Jar')->scrapProxies;

        if (! in_array('sync', $params, true)) {
            $this->listProxies($settings, $configured);

            return EXIT_SUCCESS;
        }

        $this->syncProxies($settings, $configured, in_array('prune', $params, true) || in_array('--prune', $params, true));

        return EXIT_SUCCESS;
    }

    /**
     * @param array<string, string> $configured proxies from the configuration
     */
    private function listProxies(SettingModel $settings, array $configured): void
    {
        $proxies = $settings->allProxies();

        if ($proxies === []) {
            CLI::write('No proxies are configured in the settings table. Run: php spark jar:proxies sync');

            return;
        }

        foreach ($proxies as $proxy) {
            $state = $proxy['stopped'] ? 'stopped today' : 'usable';
            $note  = '';

            if (! isset($configured[$proxy['name']])) {
                $note = ' (not in .env)';
            } elseif ($configured[$proxy['name']] !== $proxy['value']) {
                $note = ' (URL differs from .env)';
            }

            CLI::write(sprintf('%-18s %-14s %s%s', $proxy['name'], $state, $proxy['value'], $note));
        }

        foreach (array_keys($configured) as $name) {
            if (! in_array($name, array_column($proxies, 'name'), true)) {
                CLI::write(sprintf('%-18s %-14s %s', $name, 'not in db', $configured[$name]));
            }
        }
    }

    /**
     * Copies the configured proxies into the settings table.
     *
     * @param array<string, string> $configured proxies from the configuration
     */
    private function syncProxies(SettingModel $settings, array $configured, bool $prune): void
    {
        if ($configured === []) {
            CLI::error('No proxies are configured. Set jar.scrapProxies.proxy_* in .env.');

            return;
        }

        $existing = array_column($settings->allProxies(), 'name');

        foreach ($configured as $name => $url) {
            $settings->saveProxy($name, $url);
            CLI::write((in_array($name, $existing, true) ? 'Updated ' : 'Added   ') . $name . ' -> ' . $url);
        }

        if ($prune) {
            foreach ($existing as $name) {
                if (! isset($configured[$name])) {
                    $settings->deleteProxy($name);
                    CLI::write('Removed ' . $name);
                }
            }
        }

        CLI::write('The stop flags of the existing proxies were left untouched.');
    }
}
