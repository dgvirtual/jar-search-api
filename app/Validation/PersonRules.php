<?php

namespace App\Validation;

/**
 * Predicates that validate the user supplied legal person data.
 */
class PersonRules
{
    /**
     * Validates a 9 digit Lithuanian legal person code.
     *
     * The last digit is a control number computed from the first eight.
     */
    public function isValidPersonCode(?string $code = null): bool
    {
        if ($code === null || $code === '') {
            return true;
        }

        $code = substr($code, 0, 9);

        if (! preg_match('/^\d{9}$/', $code)) {
            return false;
        }

        $digits = str_split($code);

        $sum = 0;
        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $digits[$i] * (1 + $i % 9);
        }

        $remainder = $sum % 11;

        if ($remainder === 10) {
            $sum = 0;
            for ($i = 0; $i < 8; $i++) {
                $sum += (int) $digits[$i] * (1 + ($i + 2) % 9);
            }

            $remainder = $sum % 11;

            if ($remainder === 10) {
                $remainder = 0;
            }
        }

        return $remainder === (int) $digits[8];
    }

    /**
     * A comma separated list of codes may only contain digits and commas.
     *
     * Whitespace around the commas is tolerated, because that is how users
     * write the list ("110005648, 110011925").
     */
    public function isValidCodeList(string $ids): bool
    {
        if (trim($ids) === '') {
            return true;
        }

        return (bool) preg_match('/^[0-9,\s]+$/', $ids);
    }

    /**
     * The first code of the list has to be a full 9 digit code.
     */
    public function hasValidFirstCode(string $ids): bool
    {
        if (trim($ids) === '') {
            return true;
        }

        return strlen($ids) >= 9 && is_numeric(substr($ids, 0, 9));
    }

    /**
     * A free text search value may contain letters, digits, spaces and the
     * punctuation used in company names and addresses.
     */
    public function isValidSearchText(string $text): bool
    {
        $text = trim($text);

        if ($text === '') {
            return true;
        }

        return (bool) preg_match('/^[\p{L}\p{N}\s,\.\'"\-]+$/u', $text);
    }
}
