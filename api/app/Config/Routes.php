<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->get('/', 'Home::index');
$routes->setDefaultNamespace('App\Controllers');
$routes->setDefaultController('Home');
$routes->setDefaultMethod('index');
$routes->setTranslateURIDashes(false);
$routes->set404Override('App\Controllers\Home::index');
//$routes->set404Override('App\Errors::show404');
$routes->setAutoRoute(false);
// The Auto Routing (Legacy) is very dangerous. It is easy to create vulnerable apps
// where controller filters or CSRF protection are bypassed.
// If you don't want to define all routes, please use the Auto Routing (Improved).
// Set `$autoRoutesImproved` to true in `app/Config/Feature.php` and set the following to true.
// $routes->setAutoRoute(false);

/*
 * --------------------------------------------------------------------
 * Route Definitions
 * --------------------------------------------------------------------
 */

// We get a performance increase by specifying the default
// route since we don't have to scan directories.
$routes->get('/', 'Home::index');
$routes->group('auth/v1', function($routes) {
    $routes->get("pass/(:any)", "v1\Auth::getpassword/$1");
    $routes->post("login", 'v1\Auth::login');
    $routes->post("loginrecaudacion", 'v1\Auth::loginrecaudacion');
});

$routes->group('public/v1', function($routes) {
    $routes->get("download/(:any)", "v1\File::download/$1");
});
$routes->group('api/v1', function($routes) {
    $routes->get('eventos', 'v1\Evento::index');
    $routes->get('eventos/proximos', 'v1\Evento::proximos');
    $routes->get('evento/(:num)', 'v1\Evento::show/$1');
    $routes->post('evento', 'v1\Evento::save');
    $routes->post('evento/(:num)', 'v1\Evento::save/$1');
    $routes->delete('evento/(:num)', 'v1\Evento::delete/$1');
    $routes->get('deudas', 'v1\Cartera::deudas');
});