<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests;

use Aimeos\Nestedset\NestedSetServiceProvider;
use Capell\Core\Macros\BlueprintMacros;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;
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
        $this->seedUrlManagerFixtureRelations();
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
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        if (! Schema::hasTable('languages')) {
            Schema::create('languages', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('code')->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sites')) {
            Schema::create('sites', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->unsignedBigInteger('language_id')->nullable();
                $table->timestamps();
            });
        }

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }

    private function seedUrlManagerFixtureRelations(): void
    {
        if (Schema::hasTable('users')) {
            foreach ([1, 2, 30] as $userId) {
                DB::table('users')->insertOrIgnore([
                    'id' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('languages')) {
            foreach ([1, 2, 20] as $languageId) {
                DB::table('languages')->insertOrIgnore([
                    'id' => $languageId,
                    'name' => 'English',
                    'code' => 'en-' . $languageId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('blueprints')) {
            DB::table('blueprints')->insertOrIgnore([
                'id' => 1,
                'name' => 'URL Manager Test Blueprint',
                'key' => 'url-manager-test-blueprint',
                'type' => 'site',
                'default' => true,
                'admin' => json_encode(['configurator' => 'Default'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('themes')) {
            DB::table('themes')->insertOrIgnore([
                'id' => 1,
                'name' => 'URL Manager Test Theme',
                'key' => 'url-manager-test-theme',
                'blueprint_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('sites')) {
            foreach ([1 => 1, 10 => 20] as $siteId => $languageId) {
                $site = [
                    'id' => $siteId,
                    'name' => 'URL Manager Test Site ' . $siteId,
                    'language_id' => $languageId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('sites', 'blueprint_id')) {
                    $site['blueprint_id'] = 1;
                }

                if (Schema::hasColumn('sites', 'theme_id')) {
                    $site['theme_id'] = 1;
                }

                DB::table('sites')->insertOrIgnore($site);
            }
        }
    }
}
