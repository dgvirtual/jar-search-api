<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// -------------------------------------------------------------------------
// Search UI
// -------------------------------------------------------------------------
$routes->get('/', 'Search::index');
$routes->get('search', 'Search::index');

// -------------------------------------------------------------------------
// Public API
// -------------------------------------------------------------------------
// The canonical path is /api, but the endpoint has been published as
// /api.php for years, so both URIs answer the same controller.
// Every HTTP method is routed to the controller, which answers 405 for
// anything but GET (the legacy endpoint did the same, with a JSON body).
$apiMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

$routes->match($apiMethods, 'api', 'Api::index');
$routes->match($apiMethods, 'api.php', 'Api::index');

// -------------------------------------------------------------------------
// Subscriptions
// -------------------------------------------------------------------------
// subscribe.php also serves the confirmation links that were already mailed
// out, so the legacy file name is a real route, not only an alias.
$routes->match(['GET', 'POST'], 'subscribe', 'Subscribe::index');
$routes->match(['GET', 'POST'], 'subscribe.php', 'Subscribe::index');
$routes->match(['GET', 'POST'], 'manage', 'Manage::index');
$routes->match(['GET', 'POST'], 'manage.php', 'Manage::index');

// -------------------------------------------------------------------------
// Database initialisation, data download and the scraping proxy
// -------------------------------------------------------------------------
$routes->get('import', 'Import::index');
$routes->get('import.php', 'Import::index');
$routes->get('import-api', 'Import::api');
$routes->get('import-api.php', 'Import::api');

$routes->get('download-individual', 'Download::individual');
$routes->get('download-individual.php', 'Download::individual');

// The scraper proxies of other hosts call getfile.php with the proxy key.
$routes->match(['GET', 'OPTIONS'], 'getfile', 'Proxy::index');
$routes->match(['GET', 'OPTIONS'], 'getfile.php', 'Proxy::index');
