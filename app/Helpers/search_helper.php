<?php

/**
 * Search helpers.
 *
 * The persons table keeps two derived columns filled at import time so that a
 * search never has to run a PHP callback per row:
 *
 *  - ja_pavadinimas_lc: the name, lower-cased, matched with LIKE '%word%';
 *  - adresas_norm: the address, lower-cased, punctuation turned into spaces
 *    and padded with spaces, matched token by token with LIKE '% token %'.
 *
 * @see \App\Database\JarSqlite3\Connection
 */

if (! function_exists('search_fold')) {
    /**
     * Folds a text value for case-insensitive search.
     *
     * mb_strtolower() is used (not SQLite's built-in lower()) because SQLite
     * folds ASCII only, while Lithuanian names contain Ą/Č/Ę/Ė/Į/Š/Ų/Ū/Ž.
     */
    function search_fold(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = mb_strtolower($value, 'UTF-8');
        // Normalise non-breaking spaces so multi-word values match "%word word%".
        $value = str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', $value);

        return preg_replace('/\s+/u', ' ', $value);
    }
}

if (! function_exists('search_normalize')) {
    /**
     * Normalises a text value into lower-case words separated by single spaces.
     *
     * Punctuation becomes a word separator, so "Trakų g. 8-5" becomes
     * "trakų g 8 5".
     */
    function search_normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', search_fold($value));

        return trim(preg_replace('/\s+/u', ' ', $value));
    }
}

if (! function_exists('search_normalize_stored')) {
    /**
     * The value stored in the normalised search column: space separated words
     * with one leading and one trailing space, so "% token %" always sees a
     * word boundary.
     */
    function search_normalize_stored(?string $value): string
    {
        return ' ' . (search_normalize($value) ?? '') . ' ';
    }
}

if (! function_exists('search_tokens')) {
    /**
     * Splits an address search string into normalised tokens.
     *
     * Quoted phrases are kept together, so `"Krokodilo 3-oji" Vilnius`
     * becomes `['krokodilo 3 oji', 'vilnius']`.
     *
     * @return list<string>
     */
    function search_tokens(string $input): array
    {
        preg_match_all('/"([^"]+)"|(\S+)/', $input, $matches);
        $tokens = array_map('search_normalize', array_merge($matches[1], $matches[2]));

        return array_values(array_filter($tokens, static fn (?string $token): bool => $token !== null && $token !== ''));
    }
}
