<?php

/**
 * getfile.php — scraping proxy for the Centre of Registers pages.
 *
 * The harvester of individual-enterprise names runs on several hosts so that
 * every host contributes its own IP address to the registry's daily request
 * limit. This single file is what those hosts serve: it fetches a registry
 * page on behalf of the harvester and returns it.
 *
 * It is a standalone script on purpose: it needs no framework, no Composer and
 * no database, so it can be dropped into any PHP hosting account:
 *
 *     1. copy this file to the other host, e.g. as `getfile.php` in the site root
 *     2. set the shared secret there, in one of these places:
 *          - the PROXY_API_KEY environment variable, or
 *          - a `.env` file next to the script (or one/two levels above it) with
 *            the line  PROXY_API_KEY='the-secret'
 *     3. add the URL of the copy to the proxies of the application:
 *          https://<host>/getfile.php?apikey=PROXY_API_KEY&url=
 *
 * The application serves the very same endpoint itself (app/Controllers/Proxy.php,
 * route /getfile and /getfile.php), so the rules in the two files have to match:
 * only HTTPS registry URLs are fetched, redirects are not followed, and only an
 * HTML answer is passed through.
 *
 * Keep this file compatible with PHP 7.4 — the other hosts may be older.
 */

/**
 * Browser-like user agent; the registry answers differently to unknown clients.
 */
const JAR_GETFILE_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3';

/**
 * Ends the request with an error message.
 */
function jar_getfile_error($status, $message)
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $message;
    exit;
}

/**
 * Reads a value from a .env style file. Returns null when it is not there.
 */
function jar_getfile_env_value($file, $name)
{
    if (! is_file($file) || ! is_readable($file)) {
        return null;
    }

    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    if ($lines === false) {
        jar_getfile_error(500, 'Error: unable to read proxy configuration');
    }

    foreach ($lines as $line) {
        if (! preg_match('/^\s*' . preg_quote($name, '/') . '\s*=\s*(.*?)\s*$/', $line, $matches)) {
            continue;
        }

        $value = trim($matches[1]);
        $quote = $value === '' ? '' : $value[0];

        if (strlen($value) >= 2 && ($quote === "'" || $quote === '"') && substr($value, -1) === $quote) {
            $value = substr($value, 1, -1);
        }

        return $value;
    }

    return null;
}

/**
 * The shared secret: from the environment or from a .env file near the script.
 */
function jar_getfile_api_key()
{
    $key = getenv('PROXY_API_KEY');

    if ($key === false || $key === '') {
        $key = isset($_SERVER['PROXY_API_KEY']) ? (string) $_SERVER['PROXY_API_KEY'] : '';
    }

    // `jar.proxyApiKey` is the name the CodeIgniter application uses.
    if ($key === '') {
        $key = getenv('jar.proxyApiKey') ?: '';
    }

    $directory = __DIR__;

    for ($level = 0; $level < 3; $level++) {
        if ($key !== '') {
            break;
        }

        $envFile = $directory . '/.env';
        $key     = jar_getfile_env_value($envFile, 'PROXY_API_KEY') ?? jar_getfile_env_value($envFile, 'jar.proxyApiKey') ?? '';
        $key     = trim($key);
        $directory = dirname($directory);
    }

    if ($key === '') {
        jar_getfile_error(
            500,
            'Error: proxy API key is not configured. Set the PROXY_API_KEY environment variable'
            . ' or add a line PROXY_API_KEY=\'...\' to a .env file next to ' . basename(__FILE__) . '.'
        );
    }

    return $key;
}

/**
 * Whether the URL is a page of the registry website we are allowed to fetch.
 */
function jar_getfile_is_registry_url($url)
{
    if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }

    $parts = parse_url($url);

    if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
        return false;
    }

    $host = strtolower($parts['host'] ?? '');
    $registryHost = 'registrucentras.lt';

    if ($host !== $registryHost && substr($host, -strlen('.' . $registryHost)) !== '.' . $registryHost) {
        return false;
    }

    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        return false;
    }

    return ! isset($parts['port']) || (int) $parts['port'] === 443;
}

/**
 * Fetches the page without following redirects.
 *
 * @return array{body: string, status: int, contentType: string, error: string|null}
 */
function jar_getfile_fetch($url)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => JAR_GETFILE_USER_AGENT,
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
            'header'          => 'User-Agent: ' . JAR_GETFILE_USER_AGENT . "\r\n",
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

// -------------------------------------------------------------------------
// Request handling
// -------------------------------------------------------------------------

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'GET') {
    header('Allow: GET, OPTIONS');
    jar_getfile_error(405, 'Error: only GET requests are supported');
}

$proxyApiKey = jar_getfile_api_key();

if (! isset($_GET['apikey']) || ! is_string($_GET['apikey']) || ! hash_equals($proxyApiKey, $_GET['apikey'])) {
    jar_getfile_error(401, 'Error: please provide api key');
}

if (! isset($_GET['url']) || ! is_string($_GET['url']) || $_GET['url'] === '') {
    jar_getfile_error(400, 'Error: URL parameter is missing');
}

$baseUrl = $_GET['url'];

if (! jar_getfile_is_registry_url($baseUrl)) {
    jar_getfile_error(400, 'Error: invalid Registru centras URL');
}

// Everything except our own two parameters belongs to the registry URL.
$query = $_GET;
unset($query['url'], $query['apikey']);

$fullUrl = $baseUrl;

if ($query !== []) {
    $fullUrl .= (strpos($baseUrl, '?') === false ? '?' : '&') . http_build_query($query);
}

$response = jar_getfile_fetch($fullUrl);

if ($response['error'] !== null) {
    jar_getfile_error(502, 'Error: unable to fetch upstream page: ' . $response['error']);
}

if ($response['status'] < 200 || $response['status'] >= 400) {
    $status = $response['status'] > 0 ? $response['status'] : 502;
    jar_getfile_error($status, 'Error: upstream request returned HTTP ' . $status);
}

if (! preg_match('/^text\/html(?:\s*;\s*charset=[a-z0-9._-]+)?$/iD', trim($response['contentType']))) {
    jar_getfile_error(502, 'Error: upstream response is not HTML');
}

header('Content-Type: ' . $response['contentType']);
http_response_code($response['status']);
echo $response['body'];
