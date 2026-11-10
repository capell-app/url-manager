<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Feature;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Exceptions\ForeignTableException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Override;
use ReflectionMethod;

/**
 * The bounding migration must not adopt, rewrite or later drop a foreign table that
 * happens to occupy the capacity counter's name.
 */
final class NotFoundCapacityOwnershipTest extends AbstractTestCase
{
    public function test_a_foreign_table_on_the_capacity_name_is_refused_and_left_untouched(): void
    {
        $capacity = TableName::resolve('url_manager_not_found_capacity');

        Schema::dropIfExists($capacity);
        DB::table('migrations')->where('migration', 'like', '%bound_url_manager_not_found_opportunities')->delete();
        Schema::create($capacity, function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('tracked')->default(0);
        });
        DB::table($capacity)->insert(['id' => 1, 'tracked' => 424242]);

        try {
            $migration = $this->bounding();
            new ReflectionMethod($migration, 'up')->invoke($migration);
            self::fail('The bounding migration adopted a foreign capacity table.');
        } catch (ForeignTableException) {
            self::assertSame(424242, DB::table($capacity)->where('id', 1)->value('tracked'));
        }
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...array_values(parent::getPackageProviders($app)), AdminServiceProvider::class, FrontendServiceProvider::class, UrlManagerServiceProvider::class, AdminPanelProvider::class, LivewireServiceProvider::class];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);
        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FrontendServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    }

    #[Override]
    protected function getPackageServiceName(): string
    {
        return 'capell-url-manager';
    }

    private function bounding(): object
    {
        /** @var object $migration */
        $migration = require __DIR__ . '/../../database/migrations/2026_11_04_120000_bound_url_manager_not_found_opportunities.php';

        return $migration;
    }
}
