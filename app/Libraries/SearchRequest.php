<?php

namespace App\Libraries;

use App\Validation\PersonRules;
use Config\Jar;

/**
 * Validated search parameters of an API request.
 *
 * The API is a public, long lived interface, so the parameter names and the
 * error messages are the ones the plain-PHP version used: clients (and our own
 * JavaScript) rely on them.
 */
class SearchRequest
{
    /**
     * Parameters that make a request a search request.
     */
    private const SEARCH_PARAMS = [
        'ids', 'title', 'addr', 'form', 'status', 'reg_from', 'reg_to', 'unreg_from', 'unreg_to',
    ];

    /**
     * @param array<string, mixed> $filters filters as PersonModel::search() expects them
     */
    private function __construct(
        public readonly array $filters,
        public readonly int $page,
        public readonly int $limit,
        public readonly bool $single,
        public readonly bool $debug
    ) {
    }

    /**
     * Whether the given query parameters ask for a search at all.
     *
     * @param array<string, mixed> $params
     */
    public static function isSearch(array $params): bool
    {
        foreach (self::SEARCH_PARAMS as $name) {
            if (isset($params[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds the request from raw query parameters.
     *
     * @param array<string, mixed> $params
     *
     * @throws SearchQueryException when a parameter is malformed
     */
    public static function fromParams(array $params, ?PersonRules $rules = null): self
    {
        $rules ??= new PersonRules();
        /** @var Jar $config */
        $config = config('Jar');

        $filters = [];

        foreach (['reg_from', 'reg_to', 'unreg_from', 'unreg_to'] as $dateField) {
            $value = self::stringParam($params, $dateField);
            if ($value !== '') {
                $filters[$dateField] = $value;
            }
        }

        $ids = self::stringParam($params, 'ids');
        if ($ids !== '') {
            if (! $rules->hasValidFirstCode($ids)) {
                throw new SearchQueryException('Blogai suformuota užklausa: juridinio asmens kode turi būti 9 skaičiai');
            }

            if (! $rules->isValidCodeList($ids)) {
                throw new SearchQueryException('Blogai suformuota užklausa: nenaudotini ženklai "ids" parametre');
            }

            if (! $rules->isValidPersonCode($ids)) {
                throw new SearchQueryException('Blogai suformuota užklausa: neteisingai sudarytas (pirmas) juridinio asmens kodas');
            }

            $filters['ids'] = array_values(array_filter(array_map('trim', explode(',', $ids)), static fn (string $id): bool => $id !== ''));
        }

        $title = self::stringParam($params, 'title');
        if ($title !== '') {
            if (! $rules->isValidSearchText($title)) {
                throw new SearchQueryException('Blogai suformuota užklausa: nenaudotini ženklai "title" parametre');
            }

            // Every word of the name has to match; quotes are ignored.
            $words = preg_split('/\s+/u', str_replace('"', '', $title)) ?: [];
            $filters['title'] = array_values(array_filter($words, static fn (string $word): bool => $word !== ''));
        }

        foreach (['form' => 'teisinės formos', 'status' => 'teisinio statuso'] as $field => $label) {
            $value = self::stringParam($params, $field);

            if ($value === '') {
                continue;
            }

            if (! is_numeric($value)) {
                throw new SearchQueryException('Blogai suformuota užklausa: ' . $label . ' kodas turi būti skaičius');
            }

            $filters[$field] = (int) $value;
        }

        $addr = self::stringParam($params, 'addr');
        if ($addr !== '') {
            $filters['addr'] = search_tokens($addr);
        }

        $filters['include_deregistered'] = isset($params['show_l']) && $params['show_l'] === 'true';

        $limit = $config->defaultSearchLimit;
        if (isset($params['limit'])) {
            $rawLimit = (string) $params['limit'];

            if (! preg_match('/^[0-9]+$/D', $rawLimit) || (int) $rawLimit < 1) {
                throw new SearchQueryException('Neteisingas rezultatų limitas.');
            }

            $limit = min((int) $rawLimit, $config->maxSearchLimit);
        }

        $page = 1;
        if (isset($params['page']) && is_numeric($params['page']) && (int) $params['page'] > 1) {
            $page = (int) $params['page'];
        }

        $filters['limit']  = $limit;
        $filters['offset'] = ($page - 1) * $limit;

        return new self(
            $filters,
            $page,
            $limit,
            isset($params['single']),
            ! empty($params['debug'])
        );
    }

    /**
     * Whether the client asked for the details of a single person
     * (documents registered later than the data snapshot).
     */
    public function wantsDetails(): bool
    {
        return $this->single && count($this->filters['ids'] ?? []) === 1;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function stringParam(array $params, string $name): string
    {
        if (! isset($params[$name]) || ! is_scalar($params[$name])) {
            return '';
        }

        return trim((string) $params[$name]);
    }
}
