<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to run against anything but the in-memory SQLite database.
     *
     * A cached configuration (bootstrap/cache/config.php) makes Laravel ignore
     * phpunit.xml, so the database-refreshing traits would wipe the developer's
     * real database. Fail loudly before any trait touches it.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");

        if ($app->configurationIsCached() || $connection !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException(
                'Tests must run on the in-memory SQLite database, but the configuration points at '
                ."[{$connection}]. Run `php artisan config:clear` (or `composer test`) and try again."
            );
        }

        return $app;
    }
}
