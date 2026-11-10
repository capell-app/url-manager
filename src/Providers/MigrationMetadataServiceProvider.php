<?php

declare(strict_types=1);

namespace Capell\UrlManager\Providers;

use Capell\Core\Support\Migration\MigrationRootRegistry;
use Illuminate\Support\ServiceProvider;
use Override;

final class MigrationMetadataServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {

        $this->callAfterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-app/url-manager', __DIR__ . '/../../database/migrations', [
                '2026_05_31_000001_create_url_manager_redirect_rules_table' => 'url_manager_redirect_rules',
                '2026_05_31_000002_create_url_manager_redirect_hits_table' => 'url_manager_redirect_hits',
                '2026_05_31_000003_create_url_manager_not_found_opportunities_table' => 'url_manager_not_found_opportunities',
                '2026_11_04_120000_bound_url_manager_not_found_opportunities' => 'url_manager_not_found_capacity',
            ]);
        });
    }
}
