<?php

namespace Tests\Unit;

use App\Models\IndividualModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Tests of the public CSV export of the harvested individual names.
 *
 * @internal
 */
final class IndividualExportTest extends CIUnitTestCase
{
    /**
     * @var \CodeIgniter\Database\BaseConnection
     */
    private $connection;

    /**
     * @var list<string>
     */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = db_connect();
        $this->connection->query('CREATE TABLE individual (
            ja_kodas INTEGER PRIMARY KEY,
            ja_pavadinimas TEXT,
            tikr_statusas TEXT,
            tikr_data TEXT
        )');

        $this->connection->query(
            "INSERT INTO individual VALUES
                (122319891, NULL, 'Not found (liquidated)', '2027-01-01'),
                (121814754, 'Testinė įmonė', 'Success', '2027-01-02'),
                (111485050, 'Kita įmonė', 'Success', '2026-12-31')"
        );
    }

    protected function tearDown(): void
    {
        $this->connection->query('DROP TABLE IF EXISTS individual');

        foreach ($this->files as $file) {
            foreach ([$file, $file . '.tmp'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }

        parent::tearDown();
    }

    public function testExportWritesTheWholeTableToTheCsvFile(): void
    {
        $rows = (new IndividualModel())->exportToCsv($this->targetFile());

        $this->assertSame(3, $rows);
        $this->assertSame(
            [
                'ja_kodas|ja_pavadinimas|tikr_statusas|tikr_data',
                // fputcsv quotes every value that contains a space, exactly
                // like the file that has been published for years.
                '121814754|"Testinė įmonė"|Success|2027-01-02',
                '122319891||"Not found (liquidated)"|2027-01-01',
                '111485050|"Kita įmonė"|Success|2026-12-31',
            ],
            file($this->files[0], FILE_IGNORE_NEW_LINES)
        );
    }

    public function testExportReplacesThePreviousFileAndLeavesNoTemporaryFile(): void
    {
        $path = $this->targetFile();
        file_put_contents($path, 'stale|content' . "\n");

        (new IndividualModel())->exportToCsv($path);

        $this->assertStringNotContainsString('stale', (string) file_get_contents($path));
        // The file is written next to the target and renamed into place, so the
        // download never sees a half-written export.
        $this->assertFileDoesNotExist($path . '.tmp');
    }

    private function targetFile(): string
    {
        $path          = sys_get_temp_dir() . '/jar-individual-export-test-' . getmypid() . '.csv';
        $this->files[] = $path;

        return $path;
    }
}
