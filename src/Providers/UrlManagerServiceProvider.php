<?php

declare(strict_types=1);

namespace Capell\UrlManager\Providers;

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Actions\Page\DeletePageAction;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Events\StoredCopiesOutdated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\TableName;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\UrlManager\Actions\InvalidateRedirectRuleRuntimeCacheAction;
use Capell\UrlManager\Actions\ReconcileNotFoundOpportunityLanguagesAction;
use Capell\UrlManager\Console\Commands\PruneRedirectHitsCommand;
use Capell\UrlManager\Console\Commands\ReduceStoredReferrersCommand;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Listeners\RecordRedirectForChangedPageUrl;
use Capell\UrlManager\Listeners\RecordRedirectForDeletedPage;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectHit;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\DeletedPageRedirectChoice;
use Capell\UrlManager\Support\DeletePageRedirectDialog;
use Capell\UrlManager\Support\Redirects\UrlManagerRedirectResolver;
use Filament\Support\Components\ComponentManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Override;
use Spatie\LaravelPackageTools\Package;

final class UrlManagerServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-url-manager';

    public static string $packageName = 'capell-app/url-manager';

    public static PackageTypeEnum $type = PackageTypeEnum::Plugin;

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('capell-url-manager')
            ->hasViews(self::$name)
            ->hasTranslations()
            ->hasCommand(PruneRedirectHitsCommand::class)
            ->hasCommand(ReduceStoredReferrersCommand::class)
            ->hasMigrations([
                '2026_05_31_000001_create_url_manager_redirect_rules_table',
                '2026_05_31_000002_create_url_manager_redirect_hits_table',
                '2026_05_31_000003_create_url_manager_not_found_opportunities_table',
                '2026_06_04_000001_add_priority_to_url_manager_redirect_rules_table',
                '2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table',
                '2026_09_29_120000_remove_implicit_timestamp_updates_from_url_manager',
                '2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table',
                '2026_10_21_120100_reduce_stored_redirect_hit_referrers',
                '2026_11_03_120000_add_last_seen_index_to_url_manager_not_found_opportunities_table',
                '2026_11_04_120000_bound_url_manager_not_found_opportunities',
                '2026_11_14_120000_add_source_hash_lookup_index_to_url_manager_redirect_rules_table',
                '2026_12_12_000001_convert_url_manager_timestamp_columns_to_datetime',
                '2026_12_12_000002_rename_url_manager_default_named_keys',
                '2026_12_30_000010_index_the_columns_url_manager_looks_up',
            ]);
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this
            ->registerModels()
            ->registerProtectedTables()
            ->registerRedirectResolver()
            ->registerChangedUrlListener()
            ->registerDeletedPageRedirect()
            ->registerLanguageDeletionListener()
            ->registerRetentionSchedule()
            ->registerAdminPages()
            // Resolved registries apply immediately, so preserve fresh-boot registration order.
            ->registerNotFoundCaptureMiddleware();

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
        CapellCore::registerProtectedTable(TableName::resolve('url_manager_redirect_rules'));
        CapellCore::registerProtectedTable(TableName::resolve('url_manager_redirect_hits'));
        CapellCore::registerProtectedTable(TableName::resolve('url_manager_not_found_opportunities'));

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
            // By name, as not every supported Core has it: a server stopped before it could clear what a save changed.
            Event::listen(StoredCopiesOutdated::class, [InvalidateRedirectRuleRuntimeCacheAction::class, 'handle']);
        }

        return $this;
    }

    /**
     * A deleted page's addresses answer 301 to the target the editor picks in the delete dialog (prefilled with the
     * nearest published ancestor) or 410 Gone when they pick none.
     */
    private function registerDeletedPageRedirect(): self
    {
        $this->app->singleton(DeletedPageRedirectChoice::class);

        if (class_exists(PageDeleted::class)) {
            Event::listen(PageDeleted::class, [RecordRedirectForDeletedPage::class, 'handle']);
        }

        // By name, so that a command or a public page does not load the class.
        if (class_exists(ComponentManager::class)) {
            ComponentManager::resolve()->configureUsing(DeletePageAction::class, DeletePageRedirectDialog::configure(...));
        }

        return $this;
    }

    private function registerLanguageDeletionListener(): self
    {
        // Languages soft-delete; only a permanent delete lets the foreign key null
        // language_id, so that is when the 404 opportunities must be moved first.
        Language::forceDeleting(static function (Language $language): void {
            $languageId = $language->getKey();

            if (is_int($languageId)) {
                ReconcileNotFoundOpportunityLanguagesAction::run($languageId);
            }
        });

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

        $this->callAfterResolving(FrontendRouteMiddlewareRegistry::class, $configure);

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
            // The redirect rules page supersedes the core Redirects list, so it takes that sidebar slot.
            $capellAdminManager->replaceNavigationItem(RedirectResource::class, RedirectRulesPage::class);
        };

        if ($this->app->bound(CapellAdminManager::class)) {
            $registerPages($this->app->make(CapellAdminManager::class));
        }

        $this->app->afterResolving(CapellAdminManager::class, $registerPages);
        // The menu reads the facade. An extension that used it before Admin registered leaves it holding
        // another manager than the container's, so that one is told as well. Asking before Admin has
        // registered would cause the same split, so wait until everything has booted.
        $this->app->booted(function (): void {
            if ($this->app->bound(CapellAdminManager::class) && CapellAdmin::getFacadeRoot() !== $this->app->make(CapellAdminManager::class)) {
                CapellAdmin::replaceNavigationItem(RedirectResource::class, RedirectRulesPage::class);
            }
        });

        return $this;
    }
}
