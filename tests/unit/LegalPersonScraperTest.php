<?php

namespace Tests\Unit;

use App\Libraries\LegalPersonScraper;
use App\Models\IndividualModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Tests of the registry preview page extraction.
 *
 * @internal
 */
final class LegalPersonScraperTest extends CIUnitTestCase
{
    private LegalPersonScraper $scraper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scraper = new LegalPersonScraper();
    }

    public function testExtractsTheRegisteredName(): void
    {
        $html = '<table width="100%"><tbody><tr><td>Juridinis asmuo: '
            . '<b>Adam Myszkier individuali įmonė &quot;AMKOLIS&quot;</b>, '
            . 'kodas <b>111485050</b></td></tr></tbody></table>';

        $result = $this->scraper->retrieveName($html, 111485050);

        $this->assertSame('Success', $result['status']);
        $this->assertSame('Adam Myszkier individuali įmonė "AMKOLIS"', $result['data']['ja_pavadinimas']);
    }

    public function testGenericFormLabelStaysUnresolved(): void
    {
        $result = $this->scraper->retrieveName(
            '<td>Juridinis asmuo: <b>Individuali įmonė</b>, kodas <b>111485050</b></td>',
            111485050
        );

        $this->assertSame('Generic name', $result['status']);
    }

    public function testGenericNamesOfTheCallerAreHonoured(): void
    {
        $result = $this->scraper->retrieveName(
            '<td>Juridinis asmuo: <b>Custom generic form</b>, kodas <b>111485050</b></td>',
            111485050,
            ['Custom generic form']
        );

        $this->assertSame('Generic name', $result['status']);
    }

    public function testBothEmptyDocumentPageWordingsAreRecognised(): void
    {
        $old = $this->scraper->retrieveName('Rezultatų nerasta', 111485050);
        $this->assertSame(IndividualModel::STATUS_DOCPAGE_EMPTY, $old['status']);
        $this->assertNull($old['data']['ja_pavadinimas']);

        $new = $this->scraper->retrieveName('<div class="klaida">Įrašų nerasta</div>', 121192747);
        $this->assertSame(IndividualModel::STATUS_DOCPAGE_EMPTY, $new['status']);
    }

    public function testDailyLimitPageIsReported(): void
    {
        $result = $this->scraper->retrieveName('Jūs viršijote leistiną dienos limitą', 111485050);

        $this->assertSame('Limit exceeded', $result['status']);
    }

    public function testUnrecognisedPageIsARepeat(): void
    {
        $result = $this->scraper->retrieveName('<html><body>Captcha</body></html>', 111485050);

        $this->assertSame('Repeat', $result['status']);
    }
}
