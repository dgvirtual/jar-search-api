<?php

namespace Tests\Unit;

use App\Validation\PersonRules;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PersonRulesTest extends CIUnitTestCase
{
    private PersonRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = new PersonRules();
    }

    public function testAcceptsValidPersonCode(): void
    {
        // 110005648 is a real legal person code.
        $this->assertTrue($this->rules->isValidPersonCode('110005648'));
    }

    public function testRejectsWrongControlDigit(): void
    {
        $this->assertFalse($this->rules->isValidPersonCode('110005647'));
    }

    public function testRejectsNonNumericCode(): void
    {
        $this->assertFalse($this->rules->isValidPersonCode('11000564a'));
    }

    public function testEmptyCodeIsNotAnError(): void
    {
        $this->assertTrue($this->rules->isValidPersonCode(''));
        $this->assertTrue($this->rules->isValidPersonCode(null));
    }

    public function testCodeListAllowsOnlyDigitsAndCommas(): void
    {
        $this->assertTrue($this->rules->isValidCodeList('110005648, 110011925'));
        $this->assertFalse($this->rules->isValidCodeList('110005648; DROP TABLE persons'));
    }

    public function testFirstCodeHasToBeComplete(): void
    {
        $this->assertTrue($this->rules->hasValidFirstCode('110005648'));
        $this->assertFalse($this->rules->hasValidFirstCode('12345'));
    }

    public function testSearchTextRejectsSpecialCharacters(): void
    {
        $this->assertTrue($this->rules->isValidSearchText('UAB "Krokodilo 3-oji g."'));
        $this->assertFalse($this->rules->isValidSearchText("uab%'; --"));
    }
}
