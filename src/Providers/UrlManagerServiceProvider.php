<?php

declare(strict_types=1);

namespace Capell\UrlManager\Providers;

use Capell\Admin\Support\CapellAdminManager;
use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\UrlManager\Console\Commands\PruneRedirectHitsCommand;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Listeners\RecordRedirectForChangedPageUrl;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectHit;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\UrlManagerRedirectResolver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Override;
use Spatie\LaravelPackageTools\Package;

final class UrlManagerServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-url-manager';

    public static string $packageName = 'capell-app/url-manager';

    public static PackageTypeEnum $type = PackageTypeEnum::Plugin;

    private bool $installedRuntimeBooted = false;

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('capell-url-manager')
            ->hasViews(self::$name)
            ->hasTranslations()
            ->hasCommand(PruneRedirectHitsCommand::class)
            ->hasMigrations([
                '2026_05_31_000001_create_url_manager_redirect_rules_table',
                '2026_05_31_000002_create_url_manager_redirect_hits_table',
                '2026_05_31_000003_create_url_manager_not_found_opportunities_table',
                '2026_06_04_000001_add_priority_to_url_manager_redirect_rules_table',
                '2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table',
                '2026_09_29_120000_remove_implicit_timestamp_updates_from_url_manager',
            ]);
    }

    #[Override]
    protected function bootInstalledPackage(): self
    {
        if ($this->installedRuntimeBooted) {
            return $this;
        }

        $this
            // Recovery middleware queries package tables, which only exist after installation.
            ->registerNotFoundCaptureMiddleware()
            ->registerModels()
            ->registerProtectedTables()
            ->registerRedirectResolver()
            ->registerChangedUrlListener()
            ->registerRetentionSchedule()
            ->registerAdminPages();

        $this->installedRuntimeBooted = true;

        return $this;
    }

    private function registerModels(): self
    {
        $models = [
            RedirectRule::class,
            RedirectHit::class,
            NotFoundOpportunity::class,
        ];

        $this->surface()->models($models);
        CapellCore::registerModels($models);

        return $this;
    }

    private function registerProtectedTables(): self
    {
        CapellCore::registerProtectedTable('url_manager_redirect_rules');
        CapellCore::registerProtectedTable('url_manager_redirect_hits');
        CapellCore::registerProtectedTable('url_manager_not_found_opportunities');

        return $this;
    }

    private function registerRedirectResolver(): self
    {
        if (! interface_exists(RedirectResolver::class)) {
            return $this;
        }

        if ($this->app->bound(RedirectResolver::class)) {
            $this->app->extend(
                RedirectResolver::class,
                fn (RedirectResolver $fallbackResolver): UrlManagerRedirectResolver => new UrlManagerRedirectResolver($fallbackResolver),
            );

            return $this;
        }

        $this->app->singleton(RedirectResolver::class, UrlManagerRedirectResolver::class);

        return $this;
    }

    private function registerChangedUrlListener(): self
    {
        if (class_exists(PageUrlChanged::class)) {
            Event::listen(PageUrlChanged::class, [RecordRedirectForChangedPageUrl::class, 'handle']);
        }

        return $this;
    }

    private function registerRetentionSchedule(): self
    {
        return $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command('url-manager:prune-hits')
                ->daily()
                ->withoutOverlapping();
        });
    }

    private function registerNotFoundCaptureMiddleware(): self
    {
        if (! class_exists(FrontendRouteMiddlewareRegistry::class)) {
            return $this;
        }

        $configure = static fn (FrontendRouteMiddlewareRegistry $registry): FrontendRouteMiddlewareRegistry => $registry->insertBefore('frontend.resolve', [
            RecordNotFoundOpportunityMiddleware::class,
            ServeGoneRedirectRuleMiddleware::class,
        ]);

        $this->app->afterResolving(FrontendRouteMiddlewareRegistry::class, $configure);

        if ($this->app->resolved(FrontendRouteMiddlewareRegistry::class)) {
            $configure($this->app->make(FrontendRouteMiddlewareRegistry::class));
        }

        return $this;
    }

    private function registerAdminPages(): self
    {
        if (! class_exists(CapellAdminManager::class)) {
            return $this;
        }

        $registerPages = static function (CapellAdminManager $capellAdminManager): void {
            $capellAdminManager->registerExtensionPage(self::$packageName, RedirectRulesPage::class);
            $capellAdminManager->registerExtensionPage(self::$packageName, NotFoundOpportunitiesPage::class);
        };

        if ($this->app->bound(CapellAdminManager::class)) {
            $registerPages($this->app->make(CapellAdminManager::class));
        }

        $this->app->afterResolving(CapellAdminManager::class, $registerPages);

        return $this;
    }
}
