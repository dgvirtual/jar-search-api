<?php

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    http_response_code(405);
    echo 'Error: only GET requests are supported';
    exit;
}

$proxyApiKey = getenv('PROXY_API_KEY');
if ($proxyApiKey === false || $proxyApiKey === '') {
    $envFile = dirname(__DIR__) . '/.env';
    if (is_file($envFile)) {
        $envLines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($envLines === false) {
            http_response_code(500);
            echo 'Error: unable to read proxy configuration';
            exit;
        }

        foreach ($envLines as $line) {
            if (preg_match('/^\s*PROXY_API_KEY\s*=\s*(.*?)\s*$/', $line, $matches)) {
                $proxyApiKey = trim($matches[1]);
                $quote = $proxyApiKey[0] ?? '';
                if (strlen($proxyApiKey) >= 2 && ($quote === "'" || $quote === '"')
                    && $proxyApiKey[strlen($proxyApiKey) - 1] === $quote) {
                    $proxyApiKey = substr($proxyApiKey, 1, -1);
                }
                break;
            }
        }
    }
}

if ($proxyApiKey === false || $proxyApiKey === '') {
    http_response_code(500);
    echo 'Error: proxy API key is not configured';
    exit;
}

if (!isset($_GET['apikey']) || !is_string($_GET['apikey']) || !hash_equals($proxyApiKey, $_GET['apikey'])) {
    http_response_code(401);
    echo 'Error: please provide api key';
    exit;
}

if (!isset($_GET['url']) || !is_string($_GET['url'])) {
    http_response_code(400);
    echo 'Error: URL parameter is missing';
    exit;
}

$baseUrl = $_GET['url'];
$parsedUrl = parse_url($baseUrl);
$host = is_array($parsedUrl) && isset($parsedUrl['host']) ? strtolower($parsedUrl['host']) : '';
$allowedHost = $host === 'registrucentras.lt'
    || substr($host, -strlen('.registrucentras.lt')) === '.registrucentras.lt';

if (
    filter_var($baseUrl, FILTER_VALIDATE_URL) === false
    || !is_array($parsedUrl)
    || ($parsedUrl['scheme'] ?? '') !== 'https'
    || !$allowedHost
    || isset($parsedUrl['user'])
    || isset($parsedUrl['pass'])
    || (isset($parsedUrl['port']) && $parsedUrl['port'] !== 443)
    || isset($parsedUrl['fragment'])
) {
    http_response_code(400);
    echo 'Error: invalid Registru centras URL';
    exit;
}

unset($_GET['url'], $_GET['apikey']);
$queryString = http_build_query($_GET);
$fullUrl = $baseUrl . ($queryString === '' ? '' : (strpos($baseUrl, '?') === false ? '?' : '&') . $queryString);
$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3';

if (function_exists('curl_init')) {
    $ch = curl_init($fullUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => $userAgent,
    ]);

    $response = curl_exec($ch);
    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);
        http_response_code(502);
        echo 'Error: unable to fetch upstream page: ' . $error;
        exit;
    }

    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
} else {
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 30,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => "User-Agent: {$userAgent}\r\n",
        ],
    ]);
    $response = @file_get_contents($fullUrl, false, $context);
    if ($response === false) {
        $error = error_get_last();
        http_response_code(502);
        echo 'Error: unable to fetch upstream page: ' . ($error['message'] ?? 'unknown error');
        exit;
    }

    $statusCode = 0;
    $contentType = '';
    foreach ($http_response_header ?? [] as $headerLine) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerLine, $matches)) {
            $statusCode = (int) $matches[1];
        } elseif (stripos($headerLine, 'Content-Type:') === 0) {
            $contentType = trim(substr($headerLine, strlen('Content-Type:')));
        }
    }
}

if ($statusCode < 200 || $statusCode >= 400) {
    http_response_code($statusCode > 0 ? $statusCode : 502);
    echo 'Error: upstream request returned HTTP ' . ($statusCode > 0 ? $statusCode : 502);
    exit;
}

if (
    !is_string($contentType)
    || !preg_match('/^text\/html(?:\s*;\s*charset=[a-z0-9._-]+)?$/iD', trim($contentType))
) {
    http_response_code(502);
    echo 'Error: upstream response is not HTML';
    exit;
}

header('Content-Type: ' . $contentType);
http_response_code($statusCode);
echo $response;
