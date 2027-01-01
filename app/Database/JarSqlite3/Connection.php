<?php

namespace App\Database\JarSqlite3;

use CodeIgniter\Database\SQLite3\Connection as SQLite3Connection;
use Config\Jar;
use SQLite3;
use Throwable;

/**
 * SQLite3 connection with the extra features the search needs.
 *
 * Compared to the stock driver this connection
 *
 *  - loads the SQLite3 ICU and PCRE extension binaries when configured,
 *  - registers the `utf8_lithuanian_ci` collation used by the persons table
 *    (ICU when available, a strcoll() PHP fallback otherwise) and the
 *    Lithuanian aware `LOWER()`/`REGEXP` functions,
 *  - applies the read-mostly PRAGMA tuning of the database.
 *
 * The database is the same SQLite file the plain-PHP version used.
 */
class Connection extends SQLite3Connection
{
    /**
     * Whether the extension/collation/pragma setup already ran.
     */
    private bool $jarConfigured = false;

    /**
     * Whether the SQLite3 ICU extension is loaded.
     */
    public bool $sqliteIcuExtInstalled = false;

    /**
     * Whether the SQLite3 ICU extension is configured.
     */
    public bool $sqliteIcuExtEnabled = false;

    /**
     * Whether the SQLite3 PCRE extension is loaded.
     */
    public bool $sqlitePcreExtInstalled = false;

    /**
     * Whether the SQLite3 PCRE extension is configured.
     */
    public bool $sqlitePcreExtEnabled = false;

    /**
     * Timestamp of the connection, used to report the request execution time.
     */
    private float $connectedAt = 0.0;

    /**
     * Sets up the connection right after the parent created it.
     *
     * @return void
     */
    public function initialize()
    {
        parent::initialize();

        if ($this->jarConfigured || ! $this->connID instanceof SQLite3) {
            return;
        }

        $this->jarConfigured = true;
        $this->connectedAt  = microtime(true);

        $this->registerExtensions();
        $this->applyPragmas();
    }

    /**
     * Seconds since the connection was opened, rounded for the API response.
     */
    public function getExecutionTime(): float
    {
        if ($this->connectedAt === 0.0) {
            return 0.0;
        }

        return round(microtime(true) - $this->connectedAt, 2);
    }

    /**
     * Human readable summary of the SQLite extensions, as reported by the
     * `api.php?extra=icu` endpoint.
     */
    public function extensionStatus(): string
    {
        return 'SQlite3 ICU: ' . ($this->sqliteIcuExtInstalled ? 'įdiegtas' : 'neįdiegtas')
            . '/' . ($this->sqliteIcuExtEnabled ? 'įjungtas' : 'neįjungtas')
            . '; SQlite3 PCRE: ' . ($this->sqlitePcreExtInstalled ? 'įdiegtas' : 'neįdiegtas')
            . '/' . ($this->sqlitePcreExtEnabled ? 'įjungtas' : 'neįjungtas');
    }

    /**
     * Loads the optional extension binaries and registers the fallbacks.
     */
    private function registerExtensions(): void
    {
        /** @var Jar $config */
        $config = config('Jar');

        $this->sqliteIcuExtEnabled  = $config->sqliteIcuExt !== '';
        $this->sqliteIcuExtInstalled = $this->sqliteIcuExtEnabled
            && $this->loadExtensionSafely($config->sqliteIcuExt);

        if ($this->sqliteIcuExtEnabled && $this->sqliteIcuExtInstalled) {
            // Register the ICU collation under the MySQL-like name the schema uses.
            $this->runSafely("SELECT icu_load_collation('lt', 'utf8_lithuanian_ci')");
        } else {
            $this->connID->createCollation('utf8_lithuanian_ci', static fn (string $a, string $b): int => strcoll($a, $b));
            // SQLite lower() folds ASCII only; Lithuanian names need mb_strtolower().
            $this->connID->createFunction(
                'LOWER',
                static fn (?string $value): string => mb_strtolower((string) $value, 'UTF-8'),
                1
            );
        }

        $this->sqlitePcreExtEnabled  = $config->sqlitePcreExt !== '';
        $this->sqlitePcreExtInstalled = $this->sqlitePcreExtEnabled
            && $this->loadExtensionSafely($config->sqlitePcreExt);

        if (! $this->sqlitePcreExtEnabled || ! $this->sqlitePcreExtInstalled) {
            $this->connID->createFunction(
                'REGEXP',
                static function (?string $pattern, ?string $subject): int {
                    $pattern = preg_quote(rtrim((string) $pattern, '.,;'), '/');

                    return (int) preg_match("/\\b{$pattern}\\b/u", (string) $subject);
                },
                2
            );
        }
    }

    /**
     * Applies the read-mostly tuning of the connection.
     */
    private function applyPragmas(): void
    {
        // The database is read-mostly and can be several hundred MB, so let
        // SQLite use memory instead of its 2 MB default page cache.
        $this->runSafely('PRAGMA temp_store = MEMORY');
        $this->runSafely('PRAGMA cache_size = -32768');   // 32 MB per connection
        $this->runSafely('PRAGMA mmap_size = 268435456'); // map up to 256 MB
    }

    /**
     * Loads an SQLite3 extension binary, looking next to the application and
     * in the web root when the configured name is a plain file name.
     */
    private function loadExtensionSafely(string $extension): bool
    {
        foreach ($this->extensionCandidates($extension) as $candidate) {
            try {
                if (@$this->connID->loadExtension($candidate)) {
                    return true;
                }
            } catch (Throwable) {
                // Try the next candidate.
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function extensionCandidates(string $extension): array
    {
        if (str_contains($extension, DIRECTORY_SEPARATOR)) {
            return [$extension];
        }

        return [
            $extension,
            ROOTPATH . $extension,
            FCPATH . $extension,
            WRITEPATH . $extension,
        ];
    }

    /**
     * Runs a statement that only tunes the connection; failures are ignored
     * because a missing optional feature must not break the request.
     */
    private function runSafely(string $sql): void
    {
        try {
            @$this->connID->exec($sql);
        } catch (Throwable) {
            // Optional tuning is not worth failing a request for.
        }
    }
}
