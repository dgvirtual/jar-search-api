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
     */
    public function proxiesStoppedOn(): ?string
    {
        $row = $this->db->query("SELECT date FROM settings WHERE name LIKE 'stop_proxy_%' LIMIT 1")->getRowArray();

        return $row['date'] ?? null;
    }

    /**
     * Picks a proxy that was not used most recently.
     *
     * @param list<string> $names
     *
     * @return array{name: string, value: string, date: string}|null
     */
    public function getRandomProxy(array $names): ?array
    {
        if ($names === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $rows         = $this->db->query(
            "SELECT name, value, date FROM settings WHERE name IN ({$placeholders}) ORDER BY date DESC",
            $names
        )->getResultArray();

        // Skip the most recently used proxy so the next request uses another one.
        if (count($names) > 1) {
            array_shift($rows);
        }

        shuffle($rows);

        return $rows[0] ?? null;
    }

    /**
     * Names of the proxies (without the `stop_` prefix handling) that are
     * allowed to be used today.
     *
     * @return list<string>
     */
    public function getUnstoppedProxies(): array
    {
        $rows = $this->db->query(
            "SELECT SUBSTR(name, 6) AS proxy_name FROM settings WHERE name LIKE ? AND value = ?",
            ['stop_proxy_%', 'false']
        )->getResultArray();

        return array_column($rows, 'proxy_name');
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

    private function assertTableExists(): void
    {
        if (! $this->db->tableExists('settings')) {
            throw new RuntimeException('The settings table is missing; the database has not been initialised yet.');
        }
    }
}
