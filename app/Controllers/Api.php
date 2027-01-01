<?php

namespace App\Controllers;

use App\Libraries\ApiResponder;
use App\Libraries\LegalPersonScraper;
use App\Libraries\RequestLog;
use App\Libraries\SearchQueryException;
use App\Libraries\SearchRequest;
use App\Models\FormModel;
use App\Models\PersonModel;
use App\Models\StatusModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * The public read-only API.
 *
 * It answers on `/api` and, for backwards compatibility, on the legacy
 * `/api.php` path with exactly the query parameters and JSON envelope the
 * plain-PHP version used.
 */
class Api extends BaseController
{
    /**
     * @var array<string, string> legal form / legal status labels
     */
    private const EXTRA_CLASSIFIERS = [
        'forms'    => 'form',
        'statuses' => 'stat',
    ];

    public function index(): ResponseInterface
    {
        $responder = new ApiResponder($this->response, $this->request->getHeaderLine('If-None-Match'));

        if (! $this->databaseExists()) {
            // No database yet: send the client to the import page, like the
            // legacy endpoint did.
            return redirect()->to(site_url('import'));
        }

        if ($this->request->getMethod() === 'OPTIONS') {
            return $responder->preflight();
        }

        // HEAD is answered like GET: a client may read the ETag of a cached
        // answer without downloading the body (Apache drops the body itself).
        $method = $this->request->getMethod();

        if ($method !== 'GET' && $method !== 'HEAD') {
            $this->response->setHeader('Allow', 'GET, HEAD, OPTIONS');

            return $responder->respond(405, 'Tokio metodo nėra');
        }

        $params = $this->request->getGet() ?? [];

        $extra = $params['extra'] ?? null;
        if ($extra === 'icu') {
            return $responder->respond(200, 'Duomenys sėkmingai gauti', [
                'icuStatus' => $this->connection()->extensionStatus(),
            ]);
        }

        if (is_string($extra) && isset(self::EXTRA_CLASSIFIERS[$extra])) {
            return $responder->respond(
                200,
                'Duomenys sėkmingai gauti: ' . $extra,
                $this->classifierRows($extra),
                null,
                null,
                true,
                $this->executionTime()
            );
        }

        if (! SearchRequest::isSearch($params)) {
            return $responder->respond(400, 'Blogai suformuota užklausa', [], null, null, false, $this->executionTime());
        }

        (new RequestLog())->log($params);

        try {
            $search = SearchRequest::fromParams($params);
        } catch (SearchQueryException $exception) {
            return $responder->respond(400, $exception->getMessage(), [], null, null, false, $this->executionTime());
        }

        $persons = new PersonModel();

        if ($search->debug) {
            return $this->debugResponse($persons, $search);
        }

        $result  = $persons->search($search->filters);
        $rows    = $result['rows'];
        $queries = null;

        if ($search->wantsDetails() && $rows !== []) {
            $details = $this->detailsFor((int) $rows[0]['ja_kodas'], $rows[0]['formavimo_data'] ?? null);
            $rows[0] = array_merge($rows[0], $details['person']);
            $queries = $details['queries'];
        }

        if ($rows === []) {
            return $responder->respond(
                404,
                'Duomenų pagal užklausą rasti nepavyko. Patikrinkite, ar teisingai įvedėte paieškos tekstą ir kitus parametrus. ',
                [],
                null,
                null,
                false,
                $this->executionTime()
            );
        }

        return $responder->respond(
            200,
            'Success',
            $rows,
            $queries,
            [
                'returned' => count($rows),
                'total'    => $result['total'],
                'page'     => $search->page,
                'limit'    => $search->limit,
            ],
            true,
            $this->executionTime()
        );
    }

    /**
     * Legal forms or legal statuses as a plain list.
     *
     * @return list<array<string, mixed>>
     */
    private function classifierRows(string $extra): array
    {
        return $extra === 'forms'
            ? (new FormModel())->ordered()
            : (new StatusModel())->ordered();
    }

    /**
     * Adds the "documents registered after the data snapshot" information to
     * a single person result.
     *
     * @return array{person: array<string, mixed>, queries: string|null}
     */
    private function detailsFor(int $personCode, ?string $snapshotDate): array
    {
        $scraper = new LegalPersonScraper();
        $events  = $scraper->checkLaterDocuments($personCode, $snapshotDate);

        if (! empty($events['new_events'])) {
            $changeInfo = $events['new_events'];
        } elseif (! ($events['success'] ?? false)) {
            $changeInfo = false;
        } else {
            $changeInfo = [];
        }

        return ['person' => ['pakeitimai_po_formavimo' => $changeInfo], 'queries' => $events['queries'] ?? null];
    }

    /**
     * Plain text dump of the generated SQL, as the `debug` parameter always did.
     */
    private function debugResponse(PersonModel $persons, SearchRequest $search): ResponseInterface
    {
        $select = $persons->selectQuery($search->filters);
        $count  = $persons->countQuery($search->filters);

        $body = "SQL Query: " . htmlspecialchars($select['sql'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
            . 'Parameters: ' . htmlspecialchars(implode(', ', $select['params']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n\n"
            . "Count Query: " . htmlspecialchars($count['sql'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
            . 'Parameters: ' . htmlspecialchars(implode(', ', $count['params']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";

        return $this->response->setStatusCode(200)->setBody($body)->setHeader('Content-Type', 'text/plain; charset=UTF-8');
    }
}
