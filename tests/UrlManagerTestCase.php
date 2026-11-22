<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests;

use Aimeos\Nestedset\NestedSetServiceProvider;
use Capell\Core\Macros\BlueprintMacros;
use Capell\Core\Providers\CapellServiceProvider;
use Capell\Tests\Support\Concerns\IsolatesTestbenchPaths;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Override;
use RuntimeException;
use Spatie\LaravelData\LaravelDataServiceProvider;

class UrlManagerTestCase extends TestCase
{
    use DatabaseTruncation;
    use IsolatesTestbenchPaths;

    private static ?string $databasePath = null;

    #[Override]
    public static function tearDownAfterClass(): void
    {
        try {
            parent::tearDownAfterClass();
        } finally {
            // DatabaseTruncation marks the process-wide state migrated for this file-backed database.
            // A later in-memory RefreshDatabase class would then skip migrate:fresh and migrate inside
            // its test transaction, where SQLite ignores the foreign-key pragma Laravel's rebuilds need.
            RefreshDatabaseState::$migrated = false;
        }
    }

    /** @return array<class-string, class-string> */
    #[Override]
    protected function setUpTraits(): array
    {
        $traits = parent::setUpTraits();
        Lang::addNamespace('capell-url-manager', __DIR__ . '/../resources/lang');
        View::addNamespace('capell-url-manager', __DIR__ . '/../resources/views');
        config(['capell-url-manager' => require __DIR__ . '/../config/capell-url-manager.php']);
        $this->seedUrlManagerFixtureRelations();

        return $traits;
    }

    /**
     * @return array<int, class-string>
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            CapellServiceProvider::class,
            NestedSetServiceProvider::class,
            LaravelDataServiceProvider::class,
        ];
    }

    #[Override]
    protected function defineEnvironment(mixed $app): void
    {
        throw_unless($app instanceof Application, RuntimeException::class);
        // Published screenshot migrations belong to the served application,
        // not this package's independently registered test schema.
        $applicationDatabasePath = $this->databasePath() . '.application';
        (new Filesystem)->ensureDirectoryExists($applicationDatabasePath . '/migrations');
        $app->useDatabasePath($applicationDatabasePath);

        /** @var array<string, mixed> $permissionConfig */
        $permissionConfig = require dirname(__DIR__, 3) . '/vendor/spatie/laravel-permission/config/permission.php';

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', $this->databasePath());
        Config::set('database.connections.sqlite.foreign_key_constraints', false);
        Config::set('database.connections.sqlite.url');
        Config::set('permission', $permissionConfig);
        Blueprint::mixin(new BlueprintMacros);
    }

    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->timestamps();
            });
        }

        $migrator = $this->app->make(Migrator::class);
        $migrator->path(dirname(__DIR__, 3) . '/vendor/capell-app/core/database/migrations');
        $migrator->path(__DIR__ . '/../database/migrations');
    }

    protected function beforeTruncatingDatabase(): void
    {
        // migrate:fresh can remove tables cached by an earlier package schema.
        // File-backed SQLite survives application boots, but that table list does not.
        static::$allTables = [];
    }

    private function databasePath(): string
    {
        if (self::$databasePath !== null) {
            return self::$databasePath;
        }

        $databasePath = sys_get_temp_dir() . '/capell-url-manager-tests-' . bin2hex(random_bytes(16)) . '.sqlite';

        if (file_put_contents($databasePath, '', LOCK_EX) === false) {
            throw new RuntimeException('Unable to create the Redirects test database.');
        }

        self::$databasePath = $databasePath;

        $creatorPid = getmypid();

        if ($creatorPid === false) {
            throw new RuntimeException('Unable to identify the Redirects database owner.');
        }

        register_shutdown_function(static function () use ($databasePath, $creatorPid): void {
            // Forked children inherit callbacks but do not own the parent's database.
            if (getmypid() !== $creatorPid) {
                return;
            }

            if (is_file($databasePath)) {
                unlink($databasePath);
            }

            (new Filesystem)->deleteDirectory($databasePath . '.application');
        });

        return self::$databasePath;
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
                'name' => 'Redirects Test Blueprint',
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
                'name' => 'Redirects Test Theme',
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
                    'name' => 'Redirects Test Site ' . $siteId,
                    'language_id' => $languageId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('sites', 'blueprint_id')) {
                    $site['blueprint_id'] = 1;
                }

                if (Schema::hasColumn('sites', 'uuid')) {
                    $site['uuid'] = Str::uuid()->toString();
                }

                if (Schema::hasColumn('sites', 'theme_id')) {
                    $site['theme_id'] = 1;
                }

                DB::table('sites')->insertOrIgnore($site);
            }
        }
    }
}
