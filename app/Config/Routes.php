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
