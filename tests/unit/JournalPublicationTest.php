<?php

namespace Tests\Unit;

use App\Commands\JarJournalImport;
use App\Libraries\JournalParser;
use App\Models\IndividualModel;
use App\Models\JournalPublicationModel;
use CodeIgniter\CLI\Commands;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Tests of the journal index and of the names the old journals carry.
 *
 * @internal
 */
final class JournalPublicationTest extends CIUnitTestCase
{
    /**
     * @var \CodeIgniter\Database\BaseConnection
     */
    private $connection;

    protected function setUp(): void
    {
        parent::setUp();

        helper('search');

        $this->connection = db_connect();
        $this->connection->query('CREATE TABLE persons (
            ja_kodas INTEGER PRIMARY KEY,
            ja_pavadinimas TEXT,
            form_kodas INTEGER,
            stat_kodas INTEGER,
            isreg_data TEXT,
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

        $this->connection->query("INSERT INTO forms VALUES (210, 'Individuali įmonė', 'Individuali įmonė', 'Privatus')");
        $this->connection->query("INSERT INTO forms VALUES (220, 'Komanditinė ūkinė bendrija', 'Komanditinė ūkinė bendrija', 'Privatus')");
        $this->connection->query("INSERT INTO forms VALUES (310, 'Uždaroji akcinė bendrovė', 'Uždaroji akcinė bendrovė', 'Privatus')");

        $this->connection->query(
            "INSERT INTO persons (ja_kodas, ja_pavadinimas, form_kodas, stat_kodas) VALUES
                (123456789, 'Individuali įmonė', 210, 0),
                (222222222, 'Komanditinė ūkinė bendrija', 220, 0),
                (333333333, 'UAB Testinė', 310, 0)"
        );
    }

    protected function tearDown(): void
    {
        foreach (['persons', 'forms', 'individual', 'journal_publications'] as $table) {
            $this->connection->query('DROP TABLE IF EXISTS ' . $table);
        }

        parent::tearDown();
    }

    public function testIndexPageIsParsedIntoPublications(): void
    {
        $html = '<table class="list w100p" cellspacing="0">'
            . '<tr><th>Leidinio data</th><th>Leidinio numeris</th><th>&nbsp;</th></tr>'
            . '<tr class=""><td class="w40p"> 2027-01-02 </td><td class="w40p"> 2027-002 </td>'
            . '<td class="w20p"><a href="download.do?oid=353578" target="_blank">Atsisiųsti</a></td></tr>'
            // A republished journal carries a note in the date cell.
            . '<tr class="even"><td class="w40p"> 2018-06-21 <span class="color-red italic">(atnaujintas 2018-06-22 10:58)</span> </td>'
            . '<td class="w40p"> 2018-172 </td>'
            . '<td class="w20p"><a href="download.do?oid=141957" target="_blank">Atsisiųsti</a></td></tr>'
            . '</table>';

        $rows = (new JournalParser())->publicationIndex($html);

        $this->assertSame([
            ['oid' => 353578, 'published_on' => '2027-01-02', 'number' => '2027-002'],
            ['oid' => 141957, 'published_on' => '2018-06-21', 'number' => '2018-172'],
        ], $rows);
    }

    public function testIndexKeepsTheProcessedMarkWhenAPageIsAddedTwice(): void
    {
        $model = new JournalPublicationModel();
        $model->ensureSchema();

        $rows = [
            ['oid' => '353578', 'published_on' => '2027-01-02', 'number' => '2027-002'],
            ['oid' => '353478', 'published_on' => '2027-01-01', 'number' => '2027-001'],
        ];

        $this->assertSame(2, $model->addPublications($rows));
        $model->markProcessed(353578, 'names: 3');

        $this->assertSame(0, $model->addPublications($rows), 'the page was indexed already');

        $counts = $model->counts();
        $this->assertSame(2, $counts['total']);
        $this->assertSame(1, $counts['pending']);

        // Pending work is served the newest journal first.
        $this->assertSame('353478', (string) $model->pending(10)[0]['oid']);
    }

    public function testNamesOfTheJournalAreStoredOnlyWhereThePersonHasNone(): void
    {
        $entities = [
            // Individual enterprise without a name yet -> stored.
            ['ja_kodas' => 123456789, 'ja_pavadinimas' => 'IĮ Edgaras Marazas', 'forma' => 'Individuali įmonė'],
            // Partnership, also without a name -> stored.
            ['ja_kodas' => 222222222, 'ja_pavadinimas' => 'netflow, TŪB', 'forma' => 'Komanditinė ūkinė bendrija'],
            // A name that came from another source stays.
            ['ja_kodas' => 333333333, 'ja_pavadinimas' => 'UAB Kita', 'forma' => 'Uždaroji akcinė bendrovė'],
            // Only the legal form name in the entry -> not a name.
            ['ja_kodas' => 123456789, 'ja_pavadinimas' => 'Individuali įmonė', 'forma' => 'Individuali įmonė'],
        ];

        // The partnership already has a name from the scraper.
        $this->connection->query(
            "INSERT INTO individual (ja_kodas, ja_pavadinimas, tikr_statusas, tikr_data)
             VALUES (222222222, 'TŪB Tikroji', 'Success', '2026-12-31')"
        );

        $stored = (new IndividualModel())->storeJournalEntities($entities, [
            'Individuali įmonė'        => 210,
            'Komanditinė ūkinė bendrija' => 220,
            'Uždaroji akcinė bendrovė' => 310,
        ]);

        $this->assertSame(1, $stored);
        $this->assertSame('IĮ Edgaras Marazas', $this->storedName(123456789));
        $this->assertSame('TŪB Tikroji', $this->storedName(222222222), 'an existing name is never overwritten');
        $this->assertNull($this->storedName(333333333), 'a company name is not an individual enterprise name');
    }

    public function testRepublishedJournalHeadingsAreRecognised(): void
    {
        // The registry marks a republished journal with an italic note inside
        // the bold heading; the 2024-07 journals look exactly like this.
        $html = '<b>3.1 Įregistruoti juridiniai asmenys<i>&#160;(atnaujintas)</i></b><br/>'
            . '<b>UAB "Esnavela"</b>, kodas&#160;<b>306950681</b><br/>'
            . 'Teisinė forma: Uždaroji akcinė bendrovė. Teisinis statusas: Teisinis statusas neįregistruotas.<br/>'
            . 'Įregistravimo data: 2024-07-19<br/>'
            . '- - -<br/>'
            . '<b>3.2 Išregistruoti juridiniai asmenys<i>&#160;(atnaujintas)</i></b><br/>'
            . '<b>IĮ Testinė</b>, kodas&#160;<b>123456789</b><br/>'
            . 'Teisinė forma: Individuali įmonė. Teisinis statusas: Išregistruotas.<br/>'
            . 'Išregistravimo data: 2024-07-19<br/>'
            . '- - -<br/>'
            . '<h1>Document Outline</h1>';

        $entities = (new JournalParser())->parseRegistrations($html);

        $this->assertCount(2, $entities);
        $this->assertSame('UAB "Esnavela"', $entities[0]['ja_pavadinimas']);
        $this->assertSame(306950681, $entities[0]['ja_kodas']);
        $this->assertSame('IĮ Testinė', $entities[1]['ja_pavadinimas']);
        $this->assertSame(123456789, $entities[1]['ja_kodas']);
    }

    public function testEntriesOfEverySectionAreParsedNotJustTheRegistrations(): void
    {
        // 1.5 Likvidavimas names an individual enterprise that no other section
        // of this journal mentions; the last block is free text and has no
        // name/code pair of its own.
        $html = '<b>1.5 Likvidavimas</b><br/>'
            . '<b>IĮ Testinė firma</b>, kodas&#160;<b>123456789</b><br/>'
            . 'Teisinė forma: Individuali įmonė. Teisinis statusas: Likviduojamas.<br/>'
            . '- - -<br/>'
            . '<b>UAB "Kita"</b>, kodas&#160;<b>300135944</b><br/>'
            . 'Teisinė forma: Uždaroji akcinė bendrovė. Teisinis statusas: Teisinis statusas neįregistruotas.<br/>'
            . '- - -<br/>'
            . 'Pranešame, kad UAB "BAROMA" (kodas 123952540) keičia pavadinimą į UAB "SJ INTERNA".<br/>'
            . '- - -<br/>';

        $entities = (new JournalParser())->parseEntries($html);

        $this->assertCount(2, $entities);
        $this->assertSame('IĮ Testinė firma', $entities[0]['ja_pavadinimas']);
        $this->assertSame(123456789, $entities[0]['ja_kodas']);
        $this->assertSame('Individuali įmonė', $entities[0]['forma']);
        $this->assertSame('UAB "Kita"', $entities[1]['ja_pavadinimas']);
    }

    public function testExportedNamesAndJournalsCanBeImportedOnAnotherInstallation(): void
    {
        $dir = sys_get_temp_dir() . '/jar-journal-export-test-' . getmypid();
        @mkdir($dir);

        $publications = new JournalPublicationModel();
        $publications->ensureSchema();
        $publications->addPublications([
            ['oid' => '353578', 'published_on' => '2027-01-02', 'number' => '2027-002'],
            ['oid' => '353478', 'published_on' => '2027-01-01', 'number' => '2027-001'],
        ]);
        $publications->markProcessed(353578, '38 entries, 1 names');

        $individuals = new IndividualModel();
        $individuals->storeJournalName(123456789, 'IĮ Testinė');

        $this->assertSame(1, $individuals->exportNamesToCsv($dir . '/journal-names.csv'));
        $this->assertSame(1, $publications->exportProcessedToCsv($dir . '/journal-journals.csv'));

        // The other installation knows nothing yet.
        $this->connection->query('DELETE FROM individual');
        $this->connection->query('DELETE FROM journal_publications');

        $command = new JarJournalImport(service('logger'), new Commands());
        $this->assertSame(EXIT_SUCCESS, $command->run(['dir' => $dir]));

        $this->assertSame('IĮ Testinė', $this->storedName(123456789));

        $counts = $publications->counts();
        // Only the processed journals travel; the import adds the row it did
        // not know yet and marks it.
        $this->assertSame(1, $counts['total'], 'the processed journal came with the export');
        $this->assertSame(1, $counts['processed']);

        // Importing the same files again changes nothing.
        $command->run(['dir' => $dir]);
        $this->assertSame(1, $publications->counts()['processed']);

        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }

    /**
     * Name of the individual table row, or null when there is none.
     */
    private function storedName(int $personCode): ?string
    {
        $row = $this->connection
            ->query('SELECT ja_pavadinimas FROM individual WHERE ja_kodas = ?', [$personCode])
            ->getRowArray();

        return $row['ja_pavadinimas'] ?? null;
    }
}
