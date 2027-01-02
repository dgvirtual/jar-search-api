<?php

namespace App\Libraries;

use App\Models\IndividualModel;
use RuntimeException;
use Throwable;

/**
 * Reads the registry preview page of one legal person through a proxy.
 *
 * Two different pages are involved:
 *
 *  - the preview page of an individual enterprise, used to find out the real
 *    name of the person (the open data only contains the legal form name);
 *  - the document list page, used to check whether documents were registered
 *    after the open data snapshot was taken.
 */
class LegalPersonScraper
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3';

    /**
     * Fetches the preview page and extracts the person name.
     *
     * The statuses are the values of the `individual.tikr_statusas` column:
     * `Success`, `Generic name`, `Extraction error`, `docpage empty` (the
     * registry document list of the person is empty), `Limit exceeded` and
     * `Repeat` (the page was something else entirely, try again later).
     *
     * @param list<string> $genericNames names that count as "no real name yet"
     *
     * @return array{status: string, data: array{ja_kodas: int, ja_pavadinimas: ?string, tikr_statusas: string}}
     */
    public function retrieveName(string $content, int $personCode, array $genericNames = []): array
    {
        $personFound  = strpos($content, 'Juridinis asmuo:');
        $emptyPage    = strpos($content, 'Rezultatų nerasta') !== false || strpos($content, 'Įrašų nerasta') !== false;
        $limitReached = strpos($content, 'Jūs viršijote leistiną dienos limitą') !== false
            || strpos($content, 'viršijote') !== false;

        $person = [
            'ja_kodas'       => $personCode,
            'ja_pavadinimas' => null,
        ];

        if ($personFound !== false) {
            $start = strpos($content, '<b>', (int) $personFound);
            $end   = $start === false ? false : strpos($content, '</b>', $start);

            if ($start !== false && $end !== false) {
                $name = substr($content, $start + 3, $end - $start - 3);
                $name = html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $name = trim(preg_replace('/\s+/', ' ', $name));

                $person['ja_pavadinimas'] = $name;
                $person['tikr_statusas']  = in_array($name, array_merge(['Individuali įmonė'], $genericNames), true)
                    ? 'Generic name'
                    : IndividualModel::STATUS_SUCCESS;
            } else {
                $person['tikr_statusas'] = 'Extraction error';
            }
        } elseif ($emptyPage) {
            $person['tikr_statusas'] = IndividualModel::STATUS_DOCPAGE_EMPTY;
        } elseif ($limitReached) {
            $person['tikr_statusas'] = 'Limit exceeded';
        } else {
            // Most likely the registry answered with a different page (a
            // captcha or a throttle warning); try again later.
            $person['tikr_statusas'] = 'Repeat';
        }

        return ['status' => $person['tikr_statusas'], 'data' => $person];
    }

    /**
     * Checks the registry document list of a person for documents registered
     * after the data snapshot.
     *
     * @return array{success: bool, new_events?: list<array<string, string>>, queries?: string}
     */
    public function checkLaterDocuments(int $personCode, ?string $snapshotDate = null): array
    {
        $snapshotDate = $snapshotDate ?: date('Y-m-d');
        $html         = $this->fetchQuietly($this->registryUrl(config('Jar')->scrapPath) . $personCode);

        if ($html === false) {
            return ['success' => false];
        }

        $warning = '<span class="text-danger fw-bold">Statistine prasme mažai tikėtina, bet įmanoma, kad duomenys yra pasikeitę per pastarąsias 24 valandas</span>.';

        if (preg_match('/Jūs viršijote leistiną dienos limitą/', $html)) {
            $remaining = 'Svetainės užklausų limitas RC sistemoje viršytas (100 užklausų). ' . $warning;
            $success   = false;
        } elseif (preg_match('/kodas\s*<b>' . preg_quote((string) $personCode, '/') . '<\/b>/', $html)) {
            $remaining = '';
            $success   = true;
        } else {
            $remaining = 'Nepavyko gauti patikrinimo duomenų iš RC. ' . $warning;
            $success   = false;
        }

        $documents = [];

        if (preg_match('/<table[^>]*>\s*<tr[^>]*>\s*<th[^>]*>\s*Dokumentas \/ aprašymas.*?<\/table>/s', $html, $matches)) {
            $table = str_replace(['<nobr>', '</nobr>'], '', $matches[0]);

            $dom = new \DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8">' . $table, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

            foreach ($dom->getElementsByTagName('tr') as $row) {
                $columns = $row->getElementsByTagName('td');
                if ($columns->length < 4) {
                    continue;
                }

                $documentDate = trim($columns->item(3)->textContent);
                if (strtotime($documentDate) > strtotime($snapshotDate)) {
                    $documents[] = [
                        'naujas_dok'   => trim($columns->item(0)->textContent),
                        'dok_reg_data' => $documentDate,
                    ];
                }
            }
        }

        return ['new_events' => $documents, 'queries' => $remaining, 'success' => $success];
    }

    /**
     * Downloads a page, following redirects.
     *
     * @throws RuntimeException when the page could not be fetched
     */
    public function fetch(string $url): string
    {
        $response = $this->request($url);

        if ($response['error'] !== null) {
            throw new RuntimeException('Unable to fetch page: ' . $response['error']);
        }

        if ($response['status'] < 200 || $response['status'] >= 400) {
            throw new RuntimeException('Request returned HTTP ' . $response['status'] . '.');
        }

        return $response['body'];
    }

    /**
     * Fetches a page and reports what happened instead of throwing.
     *
     * A scraping proxy can fail in many ways (a broken endpoint, a 500, a
     * captcha wall, a rate limit). Turning all of them into an exception made
     * the caller disable the proxy for the rest of the day on the first
     * hiccup, so the caller needs the facts: the HTTP status, the content type
     * and the transport error, if any.
     *
     * `status` is the status of the *final* response (redirects are followed)
     * and `ok` only says that the request itself went through.
     *
     * @return array{ok: bool, status: int, contentType: string, body: string, error: string|null}
     */
    public function request(string $url): array
    {
        if (! function_exists('curl_init')) {
            $response = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 30]]));

            if ($response === false) {
                $error = error_get_last();

                return [
                    'ok'          => false,
                    'status'      => 0,
                    'contentType' => '',
                    'body'        => '',
                    'error'       => $error['message'] ?? 'unknown error',
                ];
            }

            return ['ok' => true, 'status' => 200, 'contentType' => 'text/html', 'body' => $response, 'error' => null];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => 0,
            CURLOPT_USERAGENT      => self::USER_AGENT,
        ]);

        $body    = curl_exec($ch);
        $error   = curl_error($ch);
        $status  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type    = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'contentType' => '', 'body' => '', 'error' => $error !== '' ? $error : 'request failed'];
        }

        return [
            'ok'          => true,
            'status'      => $status,
            'contentType' => $type,
            'body'        => (string) $body,
            'error'       => null,
        ];
    }

    /**
     * Explains why a response cannot be used as a registry page.
     *
     * Returns null when the response looks like an HTML page we can parse.
     *
     * @param array{ok: bool, status: int, contentType: string, body: string, error: string|null} $response
     */
    public function unusableReason(array $response): ?string
    {
        if (! $response['ok']) {
            return 'request failed (' . $response['error'] . ')';
        }

        if ($response['status'] < 200 || $response['status'] >= 400) {
            return 'HTTP ' . $response['status'];
        }

        if ($response['body'] === '') {
            return 'empty response';
        }

        if ($response['contentType'] !== '' && ! preg_match('/^text\/html\b/i', trim($response['contentType']))) {
            return 'not HTML (' . $response['contentType'] . ')';
        }

        return null;
    }

    private function registryUrl(string $path): string
    {
        return config('Jar')->registryUrl($path);
    }

    /**
     * Fetches a page without throwing; used where a failure is a normal
     * outcome (the document check of the details modal).
     */
    private function fetchQuietly(string $url): string|false
    {
        try {
            return $this->fetch($url);
        } catch (Throwable) {
            return false;
        }
    }
}
