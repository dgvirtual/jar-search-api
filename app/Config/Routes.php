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
// The confirmation links mailed to subscribers point at /subscribe, so the
// clean path is the one the application generates. The .php aliases are kept
// because mails that were already sent contain the historical /subscribe.php
// and /manage.php URLs (confirmation and manage links live for years).
$routes->match(['GET', 'POST'], 'subscribe', 'Subscribe::index');
$routes->match(['GET', 'POST'], 'subscribe.php', 'Subscribe::index');
$routes->match(['GET', 'POST'], 'manage', 'Manage::index');
$routes->match(['GET', 'POST'], 'manage.php', 'Manage::index');

// -------------------------------------------------------------------------
// Database initialisation, data download and the scraping proxy
// -------------------------------------------------------------------------
$routes->get('import', 'Import::index');
$routes->get('import-api', 'Import::api');
// download-individual.php was the published open data URL for years.
$routes->get('download-individual', 'Download::individual');
$routes->get('download-individual.php', 'Download::individual');

// The scraper proxies of the other hosts are configured with the historical
// getfile.php URL, so that name stays as a real route next to the clean one.
$routes->match(['GET', 'OPTIONS'], 'getfile', 'Proxy::index');
$routes->match(['GET', 'OPTIONS'], 'getfile.php', 'Proxy::index');
