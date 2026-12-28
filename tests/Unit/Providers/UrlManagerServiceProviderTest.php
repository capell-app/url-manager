<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;

it('registers daily non-overlapping Redirects retention pruning', function (): void {
    $schedule = new Schedule;
    app()->instance(Schedule::class, $schedule);

    app()->singletonIf(CapellPackageRegistry::class);
    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    app()->register(UrlManagerServiceProvider::class, force: true);

    $event = collect($schedule->events())
        ->first(static fn (mixed $scheduledEvent): bool => $scheduledEvent instanceof ScheduledEvent
            && str_contains((string) $scheduledEvent->command, 'url-manager:prune-hits'));

    expect($event)->toBeInstanceOf(ScheduledEvent::class)
        ->and($event?->expression)->toBe('0 0 * * *')
        ->and($event?->withoutOverlapping)->toBeTrue();
});

it('keeps frontend recovery middleware out of uninstalled runtimes', function (bool $alreadyResolved): void {
    app()->singletonIf(CapellPackageRegistry::class);
    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName, false);
    app()->singleton(FrontendRouteMiddlewareRegistry::class);

    if ($alreadyResolved) {
        resolve(FrontendRouteMiddlewareRegistry::class);
    }

    app()->register(UrlManagerServiceProvider::class, force: true);

    expect(resolve(FrontendRouteMiddlewareRegistry::class)->all())
        ->not->toContain(RecordNotFoundOpportunityMiddleware::class)->not->toContain(ServeGoneRedirectRuleMiddleware::class);
})->with([false, true]);

it('registers installed frontend recovery middleware before page resolution', function (bool $alreadyResolved): void {
    app()->singletonIf(CapellPackageRegistry::class);
    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    app()->singleton(FrontendRouteMiddlewareRegistry::class);

    if ($alreadyResolved) {
        resolve(FrontendRouteMiddlewareRegistry::class);
    }

    app()->register(UrlManagerServiceProvider::class, force: true);
    $middleware = resolve(FrontendRouteMiddlewareRegistry::class)->all();
    $recordNotFoundPosition = array_search(RecordNotFoundOpportunityMiddleware::class, $middleware, true);
    $serveGonePosition = array_search(ServeGoneRedirectRuleMiddleware::class, $middleware, true);
    $frontendResolvePosition = array_search('frontend.resolve', $middleware, true);

    if (! is_int($recordNotFoundPosition) || ! is_int($serveGonePosition) || ! is_int($frontendResolvePosition)) {
        throw new RuntimeException('Expected installed Redirects recovery middleware.');
    }

    expect($middleware)->toContain(RecordNotFoundOpportunityMiddleware::class, ServeGoneRedirectRuleMiddleware::class)
        ->and($recordNotFoundPosition)->toBeLessThan($serveGonePosition)
        ->and($serveGonePosition)->toBeLessThan($frontendResolvePosition);
})->with([false, true]);

it('shows redirect rules in place of the core Redirects sidebar item', function (): void {
    app()->singletonIf(CapellPackageRegistry::class);
    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    app()->register(UrlManagerServiceProvider::class, force: true);

    expect(resolve(CapellAdminManager::class)->getNavigationReplacements())
        ->toMatchArray([RedirectResource::class => RedirectRulesPage::class]);
});

it('replaces the core Redirects item in the menu when an extension used the facade before Admin registered', function (): void {
    app()->singletonIf(CapellPackageRegistry::class);
    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    // What such an extension leaves behind: the facade, which the menu reads, and the container each hold a manager.
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
    $menuReads = CapellAdmin::getFacadeRoot();
    app()->singleton(CapellAdminManager::class);

    app()->register(UrlManagerServiceProvider::class, force: true);

    expect(resolve(CapellAdminManager::class))->not->toBe($menuReads)
        ->and(CapellAdmin::getNavigationReplacements())->toMatchArray([RedirectResource::class => RedirectRulesPage::class]);
});

it('lists Redirects and 404 opportunities together under Settings in the sidebar', function (): void {
    expect(RedirectRulesPage::getNavigationGroup())->toBe(NavigationGroupEnum::Settings)
        ->and(RedirectRulesPage::getNavigationGroup()->sidebarGroup())->toBe(NavigationGroupEnum::Settings)
        ->and(NotFoundOpportunitiesPage::getNavigationGroup())->toBe(NavigationGroupEnum::Settings)
        ->and(NotFoundOpportunitiesPage::getNavigationGroup()->sidebarGroup())->toBe(NavigationGroupEnum::Settings);
});
