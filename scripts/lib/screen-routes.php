<?php

/*
 * Every address Banij answers a visit at, for scripts/trace-skeletons.mjs, with
 * the words an open part of it may only be (`whereIn`), which `route:list` does
 * not tell.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Route;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$routes = [];

foreach (Route::getRoutes()->getRoutes() as $route) {
    if (in_array('GET', $route->methods(), true)) {
        $routes[] = [
            'uri' => $route->uri(),
            'name' => $route->getName(),
            'wheres' => (object) $route->wheres,
        ];
    }
}

echo json_encode($routes, JSON_THROW_ON_ERROR);
