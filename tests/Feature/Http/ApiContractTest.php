<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

it('documents every v1 API route in the OpenAPI contract', function () {
    $contract = Yaml::parseFile(base_path('docs/api/openapi.yaml'));

    $documented = collect($contract['paths'])
        ->flatMap(fn (array $operations, string $path): array => array_map(fn (string $method): string => strtoupper($method).' '.$path, array_keys($operations)))
        ->all();

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/v1/'))
        ->flatMap(fn (RoutingRoute $route): array => array_map(
            fn (string $method): string => $method.' /'.$route->uri(),
            array_diff($route->methods(), ['HEAD']),
        ))
        ->values()
        ->all();

    expect($routes)->toContain('POST /api/v1/pool/claims')
        ->and(array_diff($routes, $documented))->toBe([]);
});
