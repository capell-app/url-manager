<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests;

use Aimeos\Nestedset\NestedSetServiceProvider;
use Capell\Core\Macros\BlueprintMacros;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Lang;
use Orchestra\Testbench\TestCase;
use Override;

class UrlManagerTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Lang::addNamespace('capell-url-manager', __DIR__ . '/../resources/lang');
        config(['capell-url-manager' => require __DIR__ . '/../config/capell-url-manager.php']);
    }

    /**
     * @return array<int, class-string>
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            NestedSetServiceProvider::class,
        ];
    }

    #[Override]
    protected function defineEnvironment(mixed $app): void
    {
        /** @var array<string, mixed> $permissionConfig */
        $permissionConfig = require dirname(__DIR__, 3) . '/vendor/spatie/laravel-permission/config/permission.php';

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        Config::set('database.connections.sqlite.url');
        Config::set('permission', $permissionConfig);
        Blueprint::mixin(new BlueprintMacros);
    }

    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }
}
