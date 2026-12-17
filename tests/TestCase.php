<?php

namespace Tests;

use App\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\URL;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * The organization every database test works in by default, as the
     * admin panel or an API key would set it.
     */
    public ?Organization $organization = null;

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

        static::refuseUnsafeDatabase($app);

        return $app;
    }

    /**
     * Throw unless the application uses the in-memory SQLite database from an
     * uncached configuration.
     */
    public static function refuseUnsafeDatabase(Application $app): void
    {
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");

        if ($app->configurationIsCached() || $connection !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException(
                'Tests must run on the in-memory SQLite database, but the configuration points at '
                ."[{$connection}]. Run `php artisan config:clear` (or `composer test`) and try again."
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $traits = class_uses_recursive(static::class);

        if (isset($traits[LazilyRefreshDatabase::class]) || isset($traits[RefreshDatabase::class])) {
            $this->organization = Organization::factory()->create();
            TenantContext::set($this->organization);
            URL::defaults(['tenant' => $this->organization->slug]);
        }
    }
}
