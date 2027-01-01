<?php

namespace App\Libraries;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Builds the JSON envelope of the public API.
 *
 * The response shape is frozen because external clients depend on it:
 *
 * ```json
 * {
 *   "status_code": 200,
 *   "status_message": "Success",
 *   "execution_time": 0.12,
 *   "count": {"returned": 1, "total": 1, "page": 1, "limit": 100},
 *   "data": [...],
 *   "queries": "..."
 * }
 * ```
 *
 * `count` is only present when the caller passes one, `queries` only when a
 * value was given. Caching headers, ETag revalidation (304) and CORS headers
 * are set here as well.
 */
class ApiResponder
{
    /**
     * Seconds a cacheable response may be stored by clients.
     */
    private const CACHE_MAX_AGE = 31536000; // one year

    /**
     * @param string $ifNoneMatch value of the client's If-None-Match header
     */
    public function __construct(
        private readonly ResponseInterface $response,
        private readonly string $ifNoneMatch = ''
    ) {
    }

    /**
     * @param array<int|string, mixed>|null $count     page/total counters
     * @param string|null                   $queries   scraping diagnostics
     * @param bool                          $cache     allow long lived caching
     * @param float|string                  $execution request duration in seconds
     */
    public function respond(
        int $statusCode,
        string $statusMessage,
        array $data = [],
        ?string $queries = null,
        ?array $count = null,
        bool $cache = false,
        float|string $executionTime = 'Not measured'
    ): ResponseInterface {
        $this->response->setHeader('Access-Control-Allow-Origin', '*');
        $this->response->setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $this->response->setHeader('Access-Control-Allow-Headers', 'Content-Type');
        $this->response->setHeader('Content-Type', 'application/json');

        if ($cache) {
            $etag = md5(json_encode($data));

            // The framework fills Cache-Control with "no-store" by default and
            // setHeader() appends to an existing list, so remove it first.
            $this->response->removeHeader('Cache-Control');
            $this->response->setHeader('Cache-Control', 'public, max-age=' . self::CACHE_MAX_AGE);
            $this->response->setHeader('Expires', gmdate('D, d M Y H:i:s', time() + self::CACHE_MAX_AGE) . ' GMT');
            $this->response->setHeader('ETag', $etag);

            if ($this->ifNoneMatch === $etag) {
                return $this->response->setStatusCode(ResponseInterface::HTTP_NOT_MODIFIED)->setBody('');
            }
        }

        $body = [
            'status_code'    => $statusCode,
            'status_message' => $statusMessage,
            'execution_time' => $executionTime,
        ];

        if ($count !== null) {
            $body['count'] = $count;
        }

        $body['data'] = $data;

        if ($queries !== null) {
            $body['queries'] = $queries;
        }

        return $this->response->setStatusCode($statusCode)->setJSON($body);
    }

    /**
     * Answer to a CORS preflight request.
     */
    public function preflight(): ResponseInterface
    {
        $this->response->setHeader('Access-Control-Allow-Origin', '*');
        $this->response->setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $this->response->setHeader('Access-Control-Allow-Headers', 'Content-Type');

        return $this->response->setStatusCode(ResponseInterface::HTTP_NO_CONTENT)->setBody('');
    }
}
