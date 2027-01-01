<?php

namespace App\Models;

use CodeIgniter\Model;
use RuntimeException;

/**
 * Key/value settings of the import and scraper machinery (the `settings` table).
 *
 * Values are stored as text together with a type so that booleans and integers
 * come back as PHP scalars again.
 */
class SettingModel extends Model
{
    protected $table         = 'settings';
    protected $primaryKey    = 'id';
    protected $useTimestamps = false;
    protected $returnType    = 'array';
    protected $allowedFields = ['name', 'value', 'type', 'date'];

    /**
     * Returns a setting value. `$full` returns the whole row instead.
     *
     * @return array<string, mixed>|mixed|null
     */
    public function getSetting(string $name, bool $full = false)
    {
        $row = $this->db->query('SELECT value, type, date FROM settings WHERE name = ?', [$name])->getRowArray();

        if ($row === null) {
            return null;
        }

        if ($row['type'] === 'int') {
            $row['value'] = (int) $row['value'];
        } elseif ($row['type'] === 'bool') {
            $row['value'] = $row['value'] === 'true';
        }

        return $full ? $row : $row['value'];
    }

    /**
     * Creates a setting; returns false when a setting of that name exists.
     */
    public function createSetting(string $name, mixed $value, string $type = 'string'): bool
    {
        $this->assertTableExists();

        return $this->db->query(
            'INSERT INTO settings (name, value, type, date) VALUES (?, ?, ?, ?)',
            [$name, $this->serialize($value, $type), $type, date('Y-m-d H:i:s')]
        ) !== false;
    }

    /**
     * Updates the value (and optionally the type) of an existing setting.
     */
    public function updateSetting(string $name, mixed $value, ?string $type = null): bool
    {
        $this->assertTableExists();

        if ($type === null) {
            return $this->db->query(
                'UPDATE settings SET value = ?, date = ? WHERE name = ?',
                [$this->serialize($value, 'string'), date('Y-m-d H:i:s'), $name]
            ) !== false;
        }

        return $this->db->query(
            'UPDATE settings SET value = ?, type = ?, date = ? WHERE name = ?',
            [$this->serialize($value, $type), $type, date('Y-m-d H:i:s'), $name]
        ) !== false;
    }

    /**
     * Marks a setting as just used (the random proxy picker orders by date).
     */
    public function touchSetting(string $name): bool
    {
        return $this->db->query(
            'UPDATE settings SET date = ? WHERE name = ?',
            [date('Y-m-d H:i:s'), $name]
        ) !== false;
    }

    public function deleteSetting(string $name): bool
    {
        return $this->db->query('DELETE FROM settings WHERE name = ?', [$name]) !== false;
    }

    /**
     * Stores the progress of the database initialisation for the import page.
     */
    public function saveProgress(int|string $percent, int|string $next, string $action): void
    {
        $this->updateSetting('import_progress', $percent . '|' . $next . '|' . $action);
    }

    /**
     * Date any proxy was stopped, or null when none ever was.
     *
     * Kept for diagnostics; the scraper uses resumeProxiesStoppedBeforeToday().
     */
    public function proxiesStoppedOn(): ?string
    {
        $row = $this->db->query("SELECT date FROM settings WHERE name LIKE 'stop_proxy_%' LIMIT 1")->getRowArray();

        return $row['date'] ?? null;
    }

    /**
     * All proxy rows with their daily stop flag.
     *
     * @return list<array{name: string, value: string, stopped: bool}>
     */
    public function allProxies(): array
    {
        $rows = $this->db->query("
            SELECT p.name, p.value,
                   COALESCE(
                       (SELECT s.value FROM settings s WHERE s.name = 'stop_' || p.name),
                       'false'
                   ) AS stop_value
            FROM settings p
            WHERE p.name GLOB 'proxy_*' AND p.name NOT GLOB 'stop_proxy_*'
            ORDER BY p.name ASC
        ")->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'name'    => (string) $row['name'],
                'value'   => (string) $row['value'],
                'stopped' => (string) $row['stop_value'] === 'true',
            ],
            $rows
        );
    }

    /**
     * Adds a proxy (or updates its URL) together with its stop flag.
     */
    public function saveProxy(string $name, string $url): void
    {
        if ($this->getSetting($name) === null) {
            $this->createSetting($name, $url);
        } else {
            $this->updateSetting($name, $url);
        }

        if ($this->getSetting('stop_' . $name) === null) {
            $this->createSetting('stop_' . $name, 'false');
        }
    }

    /**
     * Removes a proxy and its stop flag.
     */
    public function deleteProxy(string $name): void
    {
        $this->deleteSetting($name);
        $this->deleteSetting('stop_' . $name);
    }

    /**
     * Proxies that may be used today, least recently used first.
     *
     * `stop_proxy_<name>` is the per-day flag that disables a proxy; a proxy
     * without the flag counts as usable.
     *
     * @return list<array{name: string, value: string, date: string}>
     */
    public function availableProxies(): array
    {
        $rows = $this->db->query("
            SELECT p.name, p.value, p.date
            FROM settings p
            WHERE p.name GLOB 'proxy_*'
              AND p.name NOT GLOB 'stop_proxy_*'
              AND COALESCE(
                    (SELECT s.value FROM settings s WHERE s.name = 'stop_' || p.name),
                    'false'
                  ) = 'false'
            ORDER BY p.date ASC, p.name ASC
        ")->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'name'  => (string) $row['name'],
                'value' => (string) $row['value'],
                'date'  => (string) $row['date'],
            ],
            $rows
        );
    }

    /**
     * Re-enables the proxies that were stopped on an earlier day.
     *
     * The registry limit is a daily one, so a stop only lasts until midnight.
     * The check uses the date of each flag on its own: looking at a single
     * arbitrary row would re-enable proxies stopped today as soon as one old
     * row exists.
     *
     * @return int number of proxies re-enabled
     */
    public function resumeProxiesStoppedBeforeToday(): int
    {
        $this->db->query(
            "UPDATE settings SET value = 'false'
             WHERE name GLOB 'stop_proxy_*' AND value = 'true' AND date < ?",
            [date('Y-m-d') . ' 00:00:00']
        );

        return $this->db->affectedRows();
    }

    /**
     * Disables one proxy for the rest of the day.
     */
    public function stopProxy(string $name): void
    {
        $this->updateSetting('stop_' . $name, true, 'bool');
    }

    /**
     * Enables or disables every proxy for today.
     */
    public function updateStopProxySettings(bool $stopped = false): bool
    {
        return $this->db->query(
            "UPDATE settings SET value = ?, date = ? WHERE name LIKE 'stop_proxy%'",
            [$stopped ? 'true' : 'false', date('Y-m-d H:i:s')]
        ) !== false;
    }

    /**
     * Number of configured scraper proxies.
     */
    public function proxyCount(): int
    {
        $row = $this->db->query(
            "SELECT COUNT(*) AS count FROM settings
             WHERE name GLOB 'proxy_*' AND name NOT GLOB 'stop_proxy_*'"
        )->getRowArray();

        return (int) ($row['count'] ?? 0);
    }

    /**
     * Boolean and integer values are stored as text.
     */
    private function serialize(mixed $value, string $type): string
    {
        return $type === 'bool' ? ($value ? 'true' : 'false') : (string) $value;
    }

    /**
     * Whether the `settings` table exists (the database may not be initialised yet).
     *
     * The uncached lookup is used on purpose: the framework caches the table
     * list per connection, and a table created later in the same process (the
     * database import, the tests) has to be seen.
     */
    public function tableExists(): bool
    {
        return $this->db->tableExists('settings', false);
    }

    private function assertTableExists(): void
    {
        if (! $this->tableExists()) {
            throw new RuntimeException('The settings table is missing; the database has not been initialised yet.');
        }
    }
}
