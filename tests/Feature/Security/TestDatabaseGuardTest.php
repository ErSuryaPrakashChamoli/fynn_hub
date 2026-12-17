<?php

use Tests\TestCase;

it('refuses to run the tests against any database but in-memory SQLite', function (string $connection, string $database) {
    config([
        'database.default' => $connection,
        "database.connections.{$connection}.database" => $database,
    ]);

    expect(fn () => TestCase::refuseUnsafeDatabase(app()))
        ->toThrow(RuntimeException::class, "the configuration points at [{$connection}]");
})->with([
    'the MySQL database' => ['mysql', 'fynn_hub'],
    'an SQLite file' => ['sqlite', '/var/lib/fynnhub/database.sqlite'],
]);

it('refuses a cached configuration, which would ignore phpunit.xml', function () {
    app()->instance('config_loaded_from_cache', true);

    expect(fn () => TestCase::refuseUnsafeDatabase(app()))
        ->toThrow(RuntimeException::class, 'Run `php artisan config:clear`');
});

it('lets the tests run on the in-memory SQLite database', function () {
    TestCase::refuseUnsafeDatabase(app());

    expect(app()->configurationIsCached())->toBeFalse()
        ->and(config('database.default'))->toBe('sqlite');
});
