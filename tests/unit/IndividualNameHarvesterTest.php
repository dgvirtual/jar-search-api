<?php

namespace Tests\Unit;

use App\Libraries\IndividualNameHarvester;
use App\Libraries\LegalPersonScraper;
use App\Models\IndividualModel;
use App\Models\SettingModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Tests of the proxy handling of the individual-name harvester.
 *
 * @internal
 */
final class IndividualNameHarvesterTest extends CIUnitTestCase
{
    /**
     * @var \CodeIgniter\Database\BaseConnection
     */
    private $connection;

    private SettingModel $settings;

    protected function setUp(): void
    {
        parent::setUp();

        helper('search');

        $this->connection = db_connect();
        $this->connection->query('CREATE TABLE settings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            value TEXT,
            type TEXT,
            date TEXT
        )');
        $this->connection->query('CREATE TABLE persons (
            ja_kodas INTEGER PRIMARY KEY,
            ja_pavadinimas TEXT,
            adresas TEXT,
            ja_reg_data TEXT,
            form_kodas INTEGER,
            stat_kodas INTEGER,
            stat_data_nuo TEXT,
            isreg_data TEXT,
            formavimo_data TEXT,
            ja_pavadinimas_lc TEXT,
            adresas_norm TEXT
        )');
        $this->connection->query('CREATE TABLE forms (
            form_kodas INTEGER PRIMARY KEY,
            form_pavadinimas TEXT,
            form_pav_ilgas TEXT,
            tipas TEXT
        )');
        $this->connection->query('CREATE TABLE individual (
            ja_kodas INTEGER PRIMARY KEY,
            ja_pavadinimas TEXT,
            tikr_statusas TEXT,
            tikr_data TEXT
        )');
        $this->connection->query('CREATE TABLE journal (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ja_kodas INTEGER NOT NULL,
            ja_pavadinimas TEXT NOT NULL,
            content TEXT,
            section TEXT,
            journal_no TEXT,
            created_at TEXT
        )');

        $this->connection->query("INSERT INTO forms VALUES (210, 'Individuali įmonė', 'Individuali įmonė', 'Privatus')");
        $this->connection->query("INSERT INTO persons (ja_kodas, ja_pavadinimas, adresas, ja_reg_data, form_kodas,
            stat_kodas, ja_pavadinimas_lc, adresas_norm)
            VALUES (121814754, 'Individuali įmonė', 'Vilnius', '2020-01-01', 210, 0, 'individuali įmonė', ' vilnius ')");

        $this->settings = new SettingModel();
    }

    protected function tearDown(): void
    {
        foreach (['settings', 'persons', 'forms', 'individual', 'journal'] as $table) {
            $this->connection->query('DROP TABLE IF EXISTS ' . $table);
        }

        parent::tearDown();
    }

    public function testBrokenProxyIsSkippedWithoutDisablingIt(): void
    {
        $this->addProxy('proxy_broken', 'https://broken.example/?url=', '2027-01-01 08:00:00');
        $this->addProxy('proxy_good', 'https://good.example/?url=', '2027-01-01 09:00:00');

        $scraper = $this->fakeScraper([
            'broken.example' => $this->response(500, ''),
            'good.example'   => $this->response(200, $this->registryPage('Testinė įmonė')),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('stored', $outcome['result']);
        $this->assertSame('Success', $outcome['status']);

        // The 500 came from the proxy, not from the registry: it stays enabled.
        $this->assertFalse($this->isStopped('proxy_broken'));
        // ... and the name was stored.
        $this->assertSame('Testinė įmonė', $this->storedName(121814754));
    }

    public function testTransportErrorIsSkippedWithoutDisablingTheProxy(): void
    {
        $this->addProxy('proxy_down', 'https://down.example/?url=', '2027-01-01 08:00:00');
        $this->addProxy('proxy_good', 'https://good.example/?url=', '2027-01-01 09:00:00');

        $scraper = $this->fakeScraper([
            'down.example' => ['ok' => false, 'status' => 0, 'contentType' => '', 'body' => '', 'error' => 'Connection refused'],
            'good.example' => $this->response(200, $this->registryPage('Testinė įmonė')),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('stored', $outcome['result']);
        $this->assertFalse($this->isStopped('proxy_down'));
        $this->assertStringContainsString('Connection refused', implode("\n", $outcome['messages']));
    }

    public function testRegistryLimitDisablesThatProxy(): void
    {
        $this->addProxy('proxy_limited', 'https://limited.example/?url=', '2027-01-01 08:00:00');
        $this->addProxy('proxy_good', 'https://good.example/?url=', '2027-01-01 09:00:00');

        $scraper = $this->fakeScraper([
            'limited.example' => $this->response(200, '<html><body>Jūs viršijote leistiną dienos limitą</body></html>'),
            'good.example'    => $this->response(200, $this->registryPage('Testinė įmonė')),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('stored', $outcome['result']);
        $this->assertTrue($this->isStopped('proxy_limited'));
        $this->assertFalse($this->isStopped('proxy_good'));
    }

    public function testUnexpectedPageDoesNotDisableTheProxy(): void
    {
        $this->addProxy('proxy_odd', 'https://odd.example/?url=', '2027-01-01 08:00:00');
        $this->addProxy('proxy_good', 'https://good.example/?url=', '2027-01-01 09:00:00');

        $scraper = $this->fakeScraper([
            'odd.example'  => $this->response(200, '<html><body>Captcha</body></html>'),
            'good.example' => $this->response(200, $this->registryPage('Testinė įmonė')),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('stored', $outcome['result']);
        $this->assertFalse($this->isStopped('proxy_odd'));
        $this->assertStringContainsString('unexpected page', implode("\n", $outcome['messages']));
    }

    public function testNoUsableProxyFailsWithoutTouchingTheData(): void
    {
        $this->addProxy('proxy_a', 'https://a.example/?url=');
        $this->addProxy('proxy_b', 'https://b.example/?url=');

        $scraper = $this->fakeScraper([
            'a.example' => $this->response(500, ''),
            'b.example' => $this->response(502, ''),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('failed', $outcome['result']);
        $this->assertStringContainsString('no proxy returned a usable page', (string) $outcome['error']);
        $this->assertNull($this->storedName(121814754));
        $this->assertFalse($this->isStopped('proxy_a'));
        $this->assertFalse($this->isStopped('proxy_b'));
    }

    public function testEveryProxyIsDisabledMeansNothingToDo(): void
    {
        $this->addProxy('proxy_a', 'https://a.example/?url=');
        $this->settings->stopProxy('proxy_a');

        $outcome = $this->harvester($this->fakeScraper([]))->scrapeOnce();

        $this->assertSame('no-proxy', $outcome['result']);
    }

    public function testStartRunRebuildsTheProxyListFromTheConfiguration(): void
    {
        // Leftovers of an older configuration: one disabled proxy that is still
        // configured, one proxy that is gone, and one whose URL changed.
        $this->addProxy('proxy_kept', 'https://kept.example/?url=');
        $this->addProxy('proxy_gone', 'https://gone.example/?url=');
        $this->addProxy('proxy_moved', 'https://old-host.example/?url=');
        $this->settings->stopProxy('proxy_kept');
        $this->settings->stopProxy('proxy_moved');

        $prepared = $this->harvester($this->fakeScraper([]))->startRun([
            'proxy_kept'  => 'https://kept.example/?url=',
            'proxy_moved' => 'https://new-host.example/?url=',
            'proxy_new'   => 'https://new.example/?url=',
        ]);

        $this->assertSame(['synced' => 3, 'removed' => 1], $prepared);

        $proxies = $this->settings->allProxies();
        $this->assertSame(['proxy_kept', 'proxy_moved', 'proxy_new'], array_column($proxies, 'name'));
        $this->assertSame(
            ['proxy_kept' => 'https://kept.example/?url=', 'proxy_moved' => 'https://new-host.example/?url=', 'proxy_new' => 'https://new.example/?url='],
            array_column($proxies, 'value', 'name')
        );

        // Every proxy of the run starts enabled.
        foreach ($proxies as $proxy) {
            $this->assertFalse($proxy['stopped'], $proxy['name'] . ' should be enabled');
        }
    }

    public function testStartRunKeepsTheLeastRecentlyUsedOrderOfUnchangedProxies(): void
    {
        $this->addProxy('proxy_used', 'https://used.example/?url=', '2027-01-02 10:00:00');
        $this->addProxy('proxy_idle', 'https://idle.example/?url=', '2027-01-01 10:00:00');

        $this->harvester($this->fakeScraper([]))->startRun([
            'proxy_used' => 'https://used.example/?url=',
            'proxy_idle' => 'https://idle.example/?url=',
        ]);

        $this->assertSame(
            ['proxy_idle', 'proxy_used'],
            array_column($this->settings->availableProxies(), 'name')
        );
    }

    public function testAProxyDisabledDuringTheRunStaysDisabledUntilTheNextRun(): void
    {
        $this->addProxy('proxy_limited', 'https://limited.example/?url=', '2027-01-01 08:00:00');
        $this->addProxy('proxy_good', 'https://good.example/?url=', '2027-01-01 09:00:00');

        $harvester = $this->harvester($this->fakeScraper([
            'limited.example' => $this->response(200, '<html><body>Jūs viršijote leistiną dienos limitą</body></html>'),
            'good.example'    => $this->response(200, $this->registryPage('Testinė įmonė')),
        ]));

        $harvester->startRun([
            'proxy_limited' => 'https://limited.example/?url=',
            'proxy_good'    => 'https://good.example/?url=',
        ]);

        $harvester->scrapeOnce();
        $this->assertTrue($this->isStopped('proxy_limited'));

        // The next run re-enables it, so a proxy that was limited yesterday (or
        // in a previous run) is tried again.
        $harvester->startRun([
            'proxy_limited' => 'https://limited.example/?url=',
            'proxy_good'    => 'https://good.example/?url=',
        ]);

        $this->assertFalse($this->isStopped('proxy_limited'));
    }

    public function testPersonsThatAreNotLiquidatedAreCheckedFirst(): void
    {
        // The person of setUp() is active, this one is liquidated (deregistered).
        $this->addPerson(122319891, 10, '1999-11-30');

        $model  = new IndividualModel();
        $target = $model->nextScrapeTarget();

        $this->assertSame(121814754, (int) $target['ja_kodas']);
        $this->assertFalse($target['liquidated']);

        // Once the active person is done, the liquidated one is checked ...
        $this->markResolved(121814754);

        $target = $model->nextScrapeTarget();

        $this->assertSame(122319891, (int) $target['ja_kodas']);
        $this->assertTrue($target['liquidated']);
    }

    public function testLiquidatedPersonWithAnEmptyDocumentPageIsNotCheckedAgain(): void
    {
        $this->addPerson(122319891, 10, '1999-11-30');
        $this->connection->query(
            "UPDATE persons SET stat_kodas = 10, isreg_data = '2001-02-02' WHERE ja_kodas = 121814754"
        );
        $this->addProxy('proxy_good', 'https://good.example/?url=');

        $scraper = $this->fakeScraper([
            'good.example' => $this->response(200, '<div class="klaida">Įrašų nerasta</div>'),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('stored', $outcome['result']);
        // The status is the observation only — the empty document page.
        $this->assertSame(IndividualModel::STATUS_DOCPAGE_EMPTY, $outcome['status']);
        $this->assertSame(IndividualModel::STATUS_DOCPAGE_EMPTY, $this->storedStatus(121814754));
        $this->assertNull($this->storedName(121814754));

        // Because the person is liquidated, that answer is final: the queue
        // moved on to the other person and 121814754 is not scraped again.
        $this->assertSame(122319891, (int) (new IndividualModel())->nextScrapeTarget()['ja_kodas']);
    }

    public function testActivePersonWithAnEmptyDocumentPageStaysInTheQueue(): void
    {
        $this->addProxy('proxy_good', 'https://good.example/?url=');

        $scraper = $this->fakeScraper([
            'good.example' => $this->response(200, '<div class="klaida">Įrašų nerasta</div>'),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('stored', $outcome['result']);
        $this->assertSame(IndividualModel::STATUS_DOCPAGE_EMPTY, $outcome['status']);

        // The same empty page of an active person is not final: it stays a
        // target, the registry may still publish documents for it.
        $this->assertSame(121814754, (int) (new IndividualModel())->nextScrapeTarget()['ja_kodas']);
    }

    public function testLiquidatedPersonWhoseNameIsFoundIsStoredAsUsual(): void
    {
        $this->connection->query(
            "UPDATE persons SET stat_kodas = 10, isreg_data = '2001-02-02' WHERE ja_kodas = 121814754"
        );
        $this->addProxy('proxy_good', 'https://good.example/?url=');

        $scraper = $this->fakeScraper([
            'good.example' => $this->response(200, $this->registryPage('Testinė įmonė')),
        ]);

        $outcome = $this->harvester($scraper)->scrapeOnce();

        $this->assertSame('Success', $outcome['status']);
        $this->assertSame('Testinė įmonė', $this->storedName(121814754));
    }

    public function testMigrationRenamesTheOldEmptyPageStatuses(): void
    {
        $this->addPerson(122319891, 10, '1999-11-30');
        $this->addPerson(122319892, 10, '1999-11-30');
        $this->addPerson(122319893, 0, null);

        // Rows stored with the older wordings, as they are in the database.
        $this->individualRow(122319891, null, 'Not found', '2027-01-02');
        $this->individualRow(122319892, null, 'Not found (liquidated)', '2027-01-02');
        $this->individualRow(122319893, null, 'Not found', '2027-01-02');

        $model   = new IndividualModel();
        $targets = $model->legacyEmptyStatusRows();

        $this->assertSame(
            [122319891, 122319892, 122319893],
            array_map('intval', array_column($targets, 'ja_kodas'))
        );

        $this->assertSame(3, $model->migrateLegacyEmptyStatuses());

        foreach ([122319891, 122319892, 122319893] as $personCode) {
            $this->assertSame(IndividualModel::STATUS_DOCPAGE_EMPTY, $this->storedStatus($personCode));
        }

        // Idempotent: nothing is left to rename.
        $this->assertSame([], $model->legacyEmptyStatusRows());
        $this->assertSame(0, $model->migrateLegacyEmptyStatuses());

        // The rename does not decide anything by itself: the rule in the target
        // condition takes the liquidated persons out of the queue and keeps the
        // active one.
        $this->markResolved(121814754);
        $this->assertSame(122319893, (int) $model->nextScrapeTarget()['ja_kodas']);
    }

    public function testReportCountersSplitTheQueueFromTheUnsolvableRows(): void
    {
        // The person of setUp() is active and has no individual row yet.
        $this->addPerson(122319891, 10, '1999-11-30');
        $this->addPerson(122319892, 0, null);
        $this->addPerson(122319893, 0, null);

        // Liquidated with an empty document page: never looked at again.
        $this->individualRow(122319891, null, IndividualModel::STATUS_DOCPAGE_EMPTY, date('Y-m-d'));
        // The same page for an active person keeps it in the queue.
        $this->individualRow(122319892, null, IndividualModel::STATUS_DOCPAGE_EMPTY, date('Y-m-d'));
        // A harvested name.
        $this->individualRow(122319893, 'Testinė įmonė', IndividualModel::STATUS_SUCCESS, date('Y-m-d'));

        $counts = (new IndividualModel())->counts();

        // Everyone whose name is missing, including the unsolvable rows.
        $this->assertSame(3, $counts['unresolvedRecords']);
        // Queue: the never tried one plus the active empty-page one.
        $this->assertSame(2, $counts['targetRecords']);
        $this->assertSame(1, $counts['untriedRecords']);
        // Outside the queue, and how many were marked like that today.
        $this->assertSame(1, $counts['docpageEmptyRecords']);
        $this->assertSame(1, $counts['docpageEmptyToday']);
        $this->assertSame(1, $counts['totalRecords']);
        $this->assertSame(1, $counts['recordsToday']);
    }

    public function testNamesFromTheJournalResolveThePersonWithoutAScrape(): void
    {
        $this->addJournalEntry(121814754, 'IĮ Testinis');

        $model = new IndividualModel();

        $this->assertSame(1, $model->harvestJournalNames());
        $this->assertSame('IĮ Testinis', $this->storedName(121814754));
        $this->assertSame(IndividualModel::STATUS_SUCCESS, $this->storedStatus(121814754));

        // The person left the scrape queue and a second run changes nothing.
        $this->assertNull($model->nextScrapeTarget());
        $this->assertSame(0, $model->harvestJournalNames());
    }

    public function testJournalEntryWithOnlyTheFormNameIsNotAName(): void
    {
        $this->addJournalEntry(121814754, 'Individuali įmonė');

        $this->assertSame(0, (new IndividualModel())->harvestJournalNames());
        $this->assertNull($this->storedStatus(121814754));
    }

    public function testTheJournalAlsoResolvesALiquidatedPersonWithAnEmptyDocumentPage(): void
    {
        $this->addPerson(122319891, 10, '1999-11-30');
        $this->individualRow(122319891, null, IndividualModel::STATUS_DOCPAGE_EMPTY, '2027-01-02');
        $this->markResolved(121814754);

        $this->assertNull((new IndividualModel())->nextScrapeTarget(), 'the person is written off');

        $this->addJournalEntry(122319891, 'IĮ Vėlyvasis');

        $this->assertSame(1, (new IndividualModel())->harvestJournalNames());
        $this->assertSame('IĮ Vėlyvasis', $this->storedName(122319891));
        $this->assertSame(IndividualModel::STATUS_SUCCESS, $this->storedStatus(122319891));
    }

    public function testAvailableProxiesPutTheLeastRecentlyUsedFirst(): void
    {
        $this->addProxy('proxy_old', 'https://old.example/?url=', '2027-01-01 10:00:00');
        $this->addProxy('proxy_new', 'https://new.example/?url=', '2027-01-02 10:00:00');

        $this->assertSame(
            ['proxy_old', 'proxy_new'],
            array_column($this->settings->availableProxies(), 'name')
        );
    }

    public function testProxyUrlIsEncodedAndPointsAtTheRegistryPage(): void
    {
        $this->addProxy('proxy_good', 'https://good.example/?url=');

        $scraper = $this->fakeScraper([
            'good.example' => $this->response(200, $this->registryPage('Testinė įmonė')),
        ]);

        $this->harvester($scraper)->scrapeOnce();

        $this->assertSame(
            ['https://good.example/?url=' . rawurlencode('https://www.registrucentras.lt/jar/p/dok.php?kod=121814754')],
            $scraper->requestedUrls
        );
    }

    private function harvester(LegalPersonScraper $scraper): IndividualNameHarvester
    {
        return new IndividualNameHarvester($this->settings, new IndividualModel(), $scraper);
    }

    private function addProxy(string $name, string $url, ?string $date = null): void
    {
        $this->settings->saveProxy($name, $url);

        if ($date !== null) {
            $this->connection->query('UPDATE settings SET date = ? WHERE name = ?', [$date, $name]);
        }
    }

    private function addPerson(int $personCode, int $statusCode, ?string $deregisteredOn): void
    {
        $this->connection->query(
            'INSERT INTO persons (ja_kodas, ja_pavadinimas, adresas, ja_reg_data, form_kodas,
                stat_kodas, isreg_data, ja_pavadinimas_lc, adresas_norm)
             VALUES (?, \'Individuali įmonė\', \'Vilnius\', \'2020-01-01\', 210, ?, ?, \'individuali įmonė\', \' vilnius \')',
            [$personCode, $statusCode, $deregisteredOn]
        );
    }

    private function individualRow(int $personCode, ?string $name, string $status, string $date): void
    {
        $this->connection->query(
            'INSERT INTO individual (ja_kodas, ja_pavadinimas, tikr_statusas, tikr_data) VALUES (?, ?, ?, ?)',
            [$personCode, $name, $status, $date]
        );
    }

    private function addJournalEntry(int $personCode, string $name): void
    {
        $this->connection->query(
            "INSERT INTO journal (ja_kodas, ja_pavadinimas, content, section, journal_no, created_at)
             VALUES (?, ?, 'tekstas', '3.1 Įregistruoti juridiniai asmenys', '2027-001', '2027-01-02 09:00:00')",
            [$personCode, $name]
        );
    }

    private function markResolved(int $personCode): void
    {
        $this->individualRow($personCode, 'Testinė įmonė', IndividualModel::STATUS_SUCCESS, '2027-01-02');
    }

    private function storedStatus(int $personCode): ?string
    {
        $row = $this->connection
            ->query('SELECT tikr_statusas FROM individual WHERE ja_kodas = ?', [$personCode])
            ->getRowArray();

        return $row['tikr_statusas'] ?? null;
    }

    private function isStopped(string $name): bool
    {
        $row = $this->connection
            ->query('SELECT value FROM settings WHERE name = ?', ['stop_' . $name])
            ->getRowArray();

        return ($row['value'] ?? 'false') === 'true';
    }

    private function storedName(int $personCode): ?string
    {
        $row = $this->connection
            ->query('SELECT ja_pavadinimas FROM individual WHERE ja_kodas = ?', [$personCode])
            ->getRowArray();

        return $row['ja_pavadinimas'] ?? null;
    }

    private function registryPage(string $name): string
    {
        return '<table><tr><td>Juridinis asmuo: <b>' . $name . '</b>, kodas <b>121814754</b></td></tr></table>';
    }

    /**
     * @return array{ok: bool, status: int, contentType: string, body: string, error: string|null}
     */
    private function response(int $status, string $body): array
    {
        return [
            'ok'          => true,
            'status'      => $status,
            'contentType' => 'text/html; charset=UTF-8',
            'body'        => $body,
            'error'       => null,
        ];
    }

    /**
     * Scraper that answers per proxy host and records the URLs it was asked
     * for. Answering by host keeps the tests independent of the order in
     * which the proxies are tried.
     *
     * @param array<string, array{ok: bool, status: int, contentType: string, body: string, error: string|null}> $responsesByHost
     */
    private function fakeScraper(array $responsesByHost): LegalPersonScraper
    {
        return new class($responsesByHost) extends LegalPersonScraper {
            /** @var list<string> */
            public array $requestedUrls = [];

            /**
             * @param array<string, array{ok: bool, status: int, contentType: string, body: string, error: string|null}> $responsesByHost
             */
            public function __construct(private array $responsesByHost)
            {
            }

            public function request(string $url): array
            {
                $this->requestedUrls[] = $url;

                $host = (string) parse_url($url, PHP_URL_HOST);

                return $this->responsesByHost[$host]
                    ?? ['ok' => true, 'status' => 200, 'contentType' => 'text/html', 'body' => '', 'error' => null];
            }
        };
    }
}
