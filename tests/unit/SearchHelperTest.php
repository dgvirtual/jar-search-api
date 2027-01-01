<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SearchHelperTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper('search');
    }

    public function testFoldLowercasesLithuanianLetters(): void
    {
        $this->assertSame('ukmergės rajono savivaldybė', search_fold('UKMERGĖS RAJONO SAVIVALDYBĖ'));
    }

    public function testFoldKeepsNullValues(): void
    {
        $this->assertNull(search_fold(null));
    }

    public function testFoldCollapsesWhitespaceAndNonBreakingSpaces(): void
    {
        $this->assertSame('uab testas', search_fold("UAB\u{00A0}  Testas"));
    }

    public function testNormalizeTurnsPunctuationIntoWordBoundaries(): void
    {
        $this->assertSame('trakų g 8 5', search_normalize('Trakų g. 8-5'));
    }

    public function testNormalizeStoredPadsTheValue(): void
    {
        $this->assertSame(' vilnius ', search_normalize_stored('Vilnius'));
        $this->assertSame('  ', search_normalize_stored(null));
    }

    public function testTokensKeepQuotedPhrasesTogether(): void
    {
        $this->assertSame(
            ['krokodilo 3 oji g', 'vilnius'],
            search_tokens('"Krokodilo 3-oji g." Vilnius')
        );
    }
}
