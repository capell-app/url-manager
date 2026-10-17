<?php

declare(strict_types=1);

use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;

it('keeps recovery middleware in place exactly once after repeated refresh', function (bool $installed): void {
    InstalledRuntimeState::run(static function () use ($installed): void {
        $app = InstalledRuntimeTestCase::boot(InstalledRuntimeParity::manifest('url-manager'), $installed, sourceRoot: dirname(__DIR__, 3));
        $registry = $app->make(FrontendRouteMiddlewareRegistry::class);
        $owned = [RecordNotFoundOpportunityMiddleware::class, ServeGoneRedirectRuleMiddleware::class];
        if (! $installed) {
            expect(array_values(array_intersect($registry->all(), $owned)))->toBe([]);
            InstalledRuntimeTestCase::prepareLateInstallMigrations($app);
            InstallPackageAction::run(CapellCore::getPackage('capell-app/url-manager'));
        }

        $middleware = $registry->all();
        $position = array_search('frontend.resolve', $middleware, true);
        throw_unless(is_int($position), RuntimeException::class);
        expect(array_slice($middleware, $position - 2, 2))->toBe($owned);
        foreach ($owned as $entry) {
            expect(array_keys($middleware, $entry, true))->toHaveCount(1);
        }

        $package = CapellCore::getPackage('capell-app/url-manager');
        RefreshInstalledPackageRuntimeAction::run($package);
        RefreshInstalledPackageRuntimeAction::run($package);
        expect($app->make(FrontendRouteMiddlewareRegistry::class))->toBe($registry)
            ->and($registry->all())->toBe($middleware);
    });
})->with(['fresh' => true, 'late with resolved registry' => false]);
