<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Health\UrlManagerHealthCheck;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Illuminate\Support\Facades\Schema;

it('reports real Redirects health diagnostics', function (): void {
    expect(UrlManagerHealthCheck::runDiagnostics())->toHaveCount(4)
        ->and(UrlManagerHealthCheck::passed())->toBeTrue();
});

it('fails Redirects health when a redirect table is missing', function (): void {
    Schema::drop('url_manager_redirect_hits');

    try {
        $check = new UrlManagerHealthCheck;

        expect($check->storageTablesCheck()->passed)->toBeFalse()
            ->and($check->missingTables())->toContain('url_manager_redirect_hits')
            ->and(UrlManagerHealthCheck::passed())->toBeFalse();
    } finally {
        $migration = require __DIR__ . '/../../../database/migrations/2026_05_31_000002_create_url_manager_redirect_hits_table.php';
        $migration->up();
    }
});

it('fails Redirects health when action metadata is missing', function (): void {
    $check = new UrlManagerHealthCheck([
        'providers' => [
            'runtime' => [UrlManagerServiceProvider::class],
            'admin' => [UrlManagerServiceProvider::class],
        ],
        'database' => [
            'requiredTables' => [
                'url_manager_redirect_rules',
                'url_manager_redirect_hits',
                'url_manager_not_found_opportunities',
            ],
        ],
    ]);

    expect($check->actionClassesCheck()->passed)->toBeFalse()
        ->and($check->actionClassesCheck()->message)->toBe('Redirects actions are not declared in capell.json.');
});

it('fails Redirects health when provider metadata is missing', function (): void {
    $check = new UrlManagerHealthCheck([
        'actions' => [
            'resolveRedirectRule' => ResolveRedirectRuleAction::class,
        ],
        'providers' => [
            'runtime' => [UrlManagerServiceProvider::class],
        ],
        'database' => [
            'requiredTables' => [
                'url_manager_redirect_rules',
                'url_manager_redirect_hits',
                'url_manager_not_found_opportunities',
            ],
        ],
    ]);

    expect($check->providerMetadataCheck()->passed)->toBeFalse()
        ->and($check->providerMetadataCheck()->message)->toContain('admin');
});
