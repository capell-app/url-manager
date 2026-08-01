<?php

declare(strict_types=1);

use Capell\UrlManager\Console\Commands\PruneRedirectHitsCommand;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Health\UrlManagerHealthCheck;
use Capell\UrlManager\Manifest\NotFoundOpportunitiesPageContribution;
use Capell\UrlManager\Manifest\RedirectRulesPageContribution;
use Capell\UrlManager\Manifest\UrlManagerConsoleCommandsContribution;
use Capell\UrlManager\Manifest\UrlManagerHealthContribution;
use Capell\UrlManager\Manifest\UrlManagerModelsContribution;
use Capell\UrlManager\Manifest\UrlManagerRetentionScheduleContribution;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectHit;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;

it('declares URL Manager owned models and protected tables', function (): void {
    $manifest = capell_json_file_array(__DIR__ . '/../../capell.json');

    expect((new RedirectRule)->getTable())->toBe('url_manager_redirect_rules')
        ->and(data_get($manifest, 'description'))->toContain("site's link equity")
        ->and(data_get($manifest, 'marketplace.summary'))->toBe('Stop losing traffic to broken links — manage redirects, auto-preserve moved page URLs, and turn repeated 404s into recovered SEO.')
        ->and(data_get($manifest, 'marketplace.description'))->toContain('CSV import/export for bulk migrations')
        ->and(data_get($manifest, 'marketplace.screenshots'))->toHaveCount(9)
        ->and((new RedirectHit)->getTable())->toBe('url_manager_redirect_hits')
        ->and((new NotFoundOpportunity)->getTable())->toBe('url_manager_not_found_opportunities')
        ->and(data_get($manifest, 'database.requiredTables'))->toBe([
            'url_manager_redirect_rules',
            'url_manager_redirect_hits',
            'url_manager_not_found_opportunities',
        ])
        ->and(data_get($manifest, 'providers.runtime'))->toContain(UrlManagerServiceProvider::class)
        ->and(data_get($manifest, 'providers.admin'))->toContain(UrlManagerServiceProvider::class)
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'admin-page',
            'class' => RedirectRulesPageContribution::class,
            'pageClass' => RedirectRulesPage::class,
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'admin-page',
            'class' => NotFoundOpportunitiesPageContribution::class,
            'pageClass' => NotFoundOpportunitiesPage::class,
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'model',
            'class' => UrlManagerModelsContribution::class,
            'modelClasses' => [
                RedirectRule::class,
                RedirectHit::class,
                NotFoundOpportunity::class,
            ],
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'console-command',
            'class' => UrlManagerConsoleCommandsContribution::class,
            'commands' => ['url-manager:prune-hits'],
            'commandClasses' => [PruneRedirectHitsCommand::class],
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'scheduled-job',
            'class' => UrlManagerRetentionScheduleContribution::class,
            'command' => 'url-manager:prune-hits',
            'frequency' => 'daily',
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'health-check',
            'class' => UrlManagerHealthContribution::class,
            'checkClass' => UrlManagerHealthCheck::class,
        ])
        ->and(data_get($manifest, 'actions'))->toHaveKeys([
            'applyRedirectImportPlan',
            'buildNotFoundRedirectSuggestions',
            'buildRedirectImportPlan',
            'convertNotFoundOpportunityToRedirect',
            'exportRedirectRules',
            'importRedirectRules',
            'importSeoSuiteBrokenLinks',
            'recordChangedUrlRedirect',
            'recordNotFoundOpportunity',
            'recordRedirectHit',
            'resolveRedirectRule',
            'upsertRedirectRule',
        ])
        ->and(data_get($manifest, 'capabilities'))->toContain(
            'seo-suite-broken-url-import',
            'url-manager-admin',
        )
        ->and(data_get($manifest, 'performance.cacheTags'))->toContain('url-manager')
        ->and(data_get($manifest, 'performance.cacheSafety.invalidationSources'))->toContain([
            'model' => RedirectRule::class,
            'events' => ['saved', 'deleted'],
        ], [
            'model' => RedirectHit::class,
            'events' => ['saved', 'deleted'],
        ], [
            'model' => NotFoundOpportunity::class,
            'events' => ['saved', 'deleted'],
        ])
        ->and(data_get($manifest, 'contributionTraceability.deferredContributions'))->toBe([]);
});

it('uses authentic installed-app evidence while keeping documentation fixtures supplementary', function (): void {
    $manifest = capell_json_file_array(__DIR__ . '/../../capell.json');
    $screenshotContract = capell_json_file_array(__DIR__ . '/../../docs/screenshots.json');
    $screenshots = data_get($manifest, 'marketplace.screenshots', []);
    $screenshotEntries = $screenshotContract['entries'] ?? null;

    throw_unless(is_array($screenshots), RuntimeException::class, 'URL Manager screenshots must be an array.');
    throw_unless(is_array($screenshotEntries), RuntimeException::class, 'URL Manager screenshot entries must be an array.');

    $requiredEntries = collect($screenshotEntries)
        ->filter(static fn (mixed $entry): bool => is_array($entry) && ($entry['required'] ?? null) === true);
    $fixtureEntries = collect($screenshotEntries)
        ->filter(static fn (mixed $entry): bool => is_array($entry) && isset($entry['fixtureKind']));

    expect($screenshots)->toHaveCount(9)
        ->and($screenshotContract['requiredEvidencePolicy'] ?? null)->toBe('distinct-required-surfaces')
        ->and($screenshotContract['auditStatus'] ?? null)->toBe('authentic-installed-app-captured')
        ->and($requiredEntries)->toHaveCount(9)
        ->and($requiredEntries->every(
            static fn (mixed $entry): bool => is_array($entry)
                && in_array($entry['evidenceKind'] ?? null, [
                    'installed-app-filament-capture',
                    'installed-app-http-capture',
                ], true),
        ))->toBeTrue()
        ->and($fixtureEntries)->toHaveCount(8)
        ->and($fixtureEntries->every(
            static fn (mixed $entry): bool => is_array($entry)
                && ($entry['required'] ?? null) === false
                && $entry['fixtureKind'] === 'documentation-outcome-fixture',
        ))->toBeTrue()
        ->and(json_encode($screenshotContract, JSON_THROW_ON_ERROR))
        ->toContain('installed-app');

    foreach ($screenshots as $screenshot) {
        throw_unless(is_array($screenshot), RuntimeException::class, 'URL Manager screenshot entries must be arrays.');

        $path = $screenshot['path'] ?? null;

        throw_unless(is_string($path), RuntimeException::class, 'URL Manager screenshot paths must be strings.');

        expect($path)->toStartWith('docs/screenshots/')
            ->and(file_exists(__DIR__ . '/../../' . $path))->toBeTrue();
    }
});
