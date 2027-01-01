<?php

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;

/**
 * Feature tests of the public API.
 *
 * The tests run against an in-memory database (the `tests` group) that uses
 * the same driver as the application, so the Lithuanian collation and the
 * folded search columns behave like in production.
 *
 * @internal
 */
final class ApiTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    /**
     * @var \CodeIgniter\Database\BaseConnection
     */
    private $connection;

    protected function setUp(): void
    {
        parent::setUp();

        helper('search');

        $this->connection = db_connect();
        $this->createSchema();
        $this->seed();
    }

    protected function tearDown(): void
    {
        foreach (['persons', 'forms', 'statuses'] as $table) {
            $this->connection->query('DROP TABLE IF EXISTS ' . $table);
        }

        parent::tearDown();
    }

    public function testFindsPersonsByPartialName(): void
    {
        $result = $this->get('api.php?title=uab');

        $result->assertStatus(200);
        $body = json_decode($result->getJSON(), true);

        $this->assertSame(200, $body['status_code']);
        $this->assertSame('Success', $body['status_message']);
        // The deregistered person is hidden by default.
        $this->assertSame(1, $body['count']['total']);
        $this->assertSame('UAB Testinė', $body['data'][0]['ja_pavadinimas']);
    }

    public function testDeregisteredPersonsAreShownOnRequest(): void
    {
        $result = $this->get('api.php?title=uab&show_l=true');
        $body   = json_decode($result->getJSON(), true);

        $this->assertSame(2, $body['count']['total']);
    }

    public function testAddressSearchMatchesWholeWordsOnly(): void
    {
        $body = json_decode($this->get('api.php?addr=vilnius')->getJSON(), true);

        $this->assertSame(1, $body['count']['total']);
        $this->assertSame('Vilnius, Gedimino pr. 1', $body['data'][0]['adresas']);

        // "gedim" is not a word boundary match of "Gedimino".
        $this->get('api.php?addr=gedim')->assertStatus(404);
    }

    public function testSearchIsCaseAndAccentedLetterInsensitive(): void
    {
        $body = json_decode($this->get('api.php?title=UKMERGĖS')->getJSON(), true);

        $this->assertSame(1, $body['count']['total']);
        $this->assertSame('Ukmergės rajono savivaldybė', $body['data'][0]['ja_pavadinimas']);
    }

    public function testClassifiersAreReturned(): void
    {
        $body = json_decode($this->get('api.php?extra=forms')->getJSON(), true);

        $this->assertSame(200, $body['status_code']);
        $this->assertSame('Uždaroji akcinė bendrovė', $body['data'][0]['form_pav_ilgas']);
    }

    public function testMalformedParameterIsRejected(): void
    {
        $result = $this->get('api.php?ids=abc');

        $result->assertStatus(400);
        $body = json_decode($result->getJSON(), true);
        $this->assertSame(400, $body['status_code']);
        $this->assertStringContainsString('9 skaičiai', $body['status_message']);
    }

    public function testNoResultsIsNotFound(): void
    {
        $result = $this->get('api.php?title=niekatokio');

        $result->assertStatus(404);
        $this->assertSame(404, json_decode($result->getJSON(), true)['status_code']);
    }

    public function testOtherMethodsAreNotAllowed(): void
    {
        $result = $this->post('api.php?title=uab');

        $result->assertStatus(405);
        $this->assertSame(405, json_decode($result->getJSON(), true)['status_code']);
    }

    public function testHeadIsAnsweredLikeGet(): void
    {
        $result = $this->call('HEAD', 'api.php?title=uab');

        $result->assertStatus(200);
        $this->assertNotEmpty($result->response()->getHeaderLine('ETag'));
    }

    public function testCacheableResponsesSendAnEtag(): void
    {
        $response = $this->get('api.php?extra=statuses')->response();

        $etag = $response->getHeaderLine('ETag');
        $this->assertNotEmpty($etag);

        $cached = $this->withHeaders(['If-None-Match' => $etag])->get('api.php?extra=statuses');
        $cached->assertStatus(304);
    }

    private function createSchema(): void
    {
        $this->connection->query('CREATE TABLE forms (
            form_kodas INTEGER PRIMARY KEY,
            form_pavadinimas TEXT,
            form_pav_ilgas TEXT,
            tipas TEXT
        )');

        $this->connection->query('CREATE TABLE statuses (
            stat_kodas INTEGER PRIMARY KEY,
            stat_pavadinimas TEXT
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
    }

    private function seed(): void
    {
        $this->connection->query("INSERT INTO forms (form_kodas, form_pavadinimas, form_pav_ilgas, tipas)
            VALUES (310, 'Uždaroji akcinė bendrovė', 'Uždaroji akcinė bendrovė', 'Privatus')");
        $this->connection->query("INSERT INTO statuses (stat_kodas, stat_pavadinimas) VALUES (0, 'Teisinis statusas')");
        $this->connection->query("INSERT INTO statuses (stat_kodas, stat_pavadinimas) VALUES (10, 'Išregistruotas')");

        $this->insertPerson(110005648, 'UAB Testinė', 'Vilnius, Gedimino pr. 1', 0, null);
        $this->insertPerson(110011925, 'UAB Išregistruota', 'Kaunas, Laisvės al. 2', 10, '2024-01-01');
        $this->insertPerson(110003259, 'Ukmergės rajono savivaldybė', 'Ukmergė, Sodo g. 3', 0, null);
    }

    private function insertPerson(int $code, string $name, string $address, int $status, ?string $deregisteredAt): void
    {
        $this->connection->query(
            'INSERT INTO persons (ja_kodas, ja_pavadinimas, adresas, ja_reg_data, form_kodas, stat_kodas,
                stat_data_nuo, isreg_data, formavimo_data, ja_pavadinimas_lc, adresas_norm)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $code, $name, $address, '2020-01-01', 310, $status, '2020-01-01', $deregisteredAt,
                '2024-06-01', search_fold($name), search_normalize_stored($address),
            ]
        );
    }
}
