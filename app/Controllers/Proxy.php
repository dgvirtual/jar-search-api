<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Scraping proxy (`getfile.php`).
 *
 * The scraper runs on several hosts; this endpoint fetches a Centre of
 * Registers page on their behalf, so that a single server has to be reachable.
 * Only registry URLs are fetched, which keeps the endpoint from being turned
 * into an open proxy.
 *
 * The other hosts do not run this application: they serve a standalone copy of
 * the same endpoint, [`deploy/getfile.php`](../../deploy/getfile.php), which is
 * deployed by copying the file. The rules of the two implementations have to
 * match — allowed URLs, no redirects, HTML answers only, same error messages.
 */
class Proxy extends BaseController
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3';

    public function index(): ResponseInterface
    {
        $this->response->setHeader('Access-Control-Allow-Origin', '*');
        $this->response->setHeader('Access-Control-Allow-Methods', 'GET, HEAD, OPTIONS');
        $this->response->setHeader('Access-Control-Allow-Headers', 'Content-Type');

        $method = $this->request->getMethod();

        if ($method === 'OPTIONS') {
            return $this->response->setStatusCode(ResponseInterface::HTTP_NO_CONTENT)->setBody('');
        }

        if ($method !== 'GET' && $method !== 'HEAD') {
            return $this->error(405, 'Error: only GET requests are supported', ['Allow' => 'GET, HEAD, OPTIONS']);
        }

        $apiKey = config('Jar')->proxyApiKey;
        if ($apiKey === '') {
            return $this->error(500, 'Error: proxy API key is not configured');
        }

        $providedKey = $this->request->getGet('apikey');
        if (! is_string($providedKey) || ! hash_equals($apiKey, $providedKey)) {
            return $this->error(401, 'Error: please provide api key');
        }

        $baseUrl = $this->request->getGet('url');
        if (! is_string($baseUrl) || $baseUrl === '') {
            return $this->error(400, 'Error: URL parameter is missing');
        }

        if (! $this->isAllowedRegistryUrl($baseUrl)) {
            return $this->error(400, 'Error: invalid Registru centras URL');
        }

        $fullUrl = $this->appendQuery($baseUrl);

        $response = $this->fetch($fullUrl);

        if ($response['error'] !== null) {
            return $this->error(502, 'Error: unable to fetch upstream page: ' . $response['error']);
        }

        if ($response['status'] < 200 || $response['status'] >= 400) {
            return $this->error($response['status'] > 0 ? $response['status'] : 502, 'Error: upstream request returned HTTP ' . ($response['status'] > 0 ? $response['status'] : 502));
        }

        if (! preg_match('/^text\/html(?:\s*;\s*charset=[a-z0-9._-]+)?$/iD', trim($response['contentType']))) {
            return $this->error(502, 'Error: upstream response is not HTML');
        }

        return $this->response->setStatusCode($response['status'])
            ->setHeader('Content-Type', $response['contentType'])
            ->setBody($response['body']);
    }

    /**
     * Only HTTPS URLs of the registry website (or its subdomains) are fetched.
     */
    private function isAllowedRegistryUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        $hostAllowed = $host === 'registrucentras.lt'
            || str_ends_with($host, '.registrucentras.lt');

        return ($parts['scheme'] ?? '') === 'https'
            && $hostAllowed
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['fragment'])
            && (! isset($parts['port']) || $parts['port'] === 443);
    }

    /**
     * Re-appends the query parameters of the original request (except the
     * proxy's own `url` and `apikey`) to the upstream URL.
     */
    private function appendQuery(string $baseUrl): string
    {
        $query = $this->request->getGet();
        unset($query['url'], $query['apikey']);

        if ($query === []) {
            return $baseUrl;
        }

        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl . $separator . http_build_query($query);
    }

    /**
     * Fetches the upstream page without following redirects.
     *
     * @return array{body: string, status: int, contentType: string, error: string|null}
     */
    private function fetch(string $url): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_USERAGENT      => self::USER_AGENT,
            ]);

            $body   = curl_exec($ch);
            $error  = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $type   = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            curl_close($ch);

            if ($body === false) {
                return ['body' => '', 'status' => 0, 'contentType' => '', 'error' => $error];
            }

            return ['body' => (string) $body, 'status' => $status, 'contentType' => $type, 'error' => null];
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => 30,
                'ignore_errors'   => true,
                'follow_location' => 0,
                'header'          => 'User-Agent: ' . self::USER_AGENT . "\r\n",
            ],
        ]);

        $body = @file_get_contents($url, false, $context);

        if ($body === false) {
            $last = error_get_last();

            return ['body' => '', 'status' => 0, 'contentType' => '', 'error' => $last['message'] ?? 'unknown error'];
        }

        $status = 0;
        $type   = '';

        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
                $status = (int) $matches[1];
            } elseif (stripos($header, 'Content-Type:') === 0) {
                $type = trim(substr($header, strlen('Content-Type:')));
            }
        }

        return ['body' => $body, 'status' => $status, 'contentType' => $type, 'error' => null];
    }

    /**
     * @param array<string, string> $headers
     */
    private function error(int $status, string $message, array $headers = []): ResponseInterface
    {
        $this->response->setStatusCode($status);

        foreach ($headers as $name => $value) {
            $this->response->setHeader($name, $value);
        }

        return $this->response->setBody($message);
    }
}
