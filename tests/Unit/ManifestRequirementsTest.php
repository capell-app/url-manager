<?php

declare(strict_types=1);

use Capell\UrlManager\Console\Commands\PruneRedirectHitsCommand;
use Capell\UrlManager\Console\Commands\ReduceStoredReferrersCommand;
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
use Spatie\LaravelPackageTools\Package;

it('declares Redirects owned models and protected tables', function (): void {
    $manifest = capell_json_file_array(__DIR__ . '/../../capell.json');
    assertCapellPackageDescription('url-manager', $manifest);

    expect((new RedirectRule)->getTable())->toBe('url_manager_redirect_rules')
        ->and(data_get($manifest, 'marketplace.summary'))->toBeString()->not->toBeEmpty()
        ->and(data_get($manifest, 'marketplace.description'))->toBeString()->not->toBeEmpty()
        ->and(data_get($manifest, 'marketplace.screenshots'))->toBeArray()->not->toBeEmpty()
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
            'label' => 'Redirects',
            'class' => RedirectRulesPageContribution::class,
            'pageClass' => RedirectRulesPage::class,
        ])
        ->and(data_get($manifest, 'contributes'))->toContain([
            'type' => 'admin-page',
            'label' => 'Broken links',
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
            'commands' => ['url-manager:prune-hits', 'url-manager:reduce-referrers'],
            'commandClasses' => [PruneRedirectHitsCommand::class, ReduceStoredReferrersCommand::class],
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
        ->and(data_get($manifest, 'performance.cacheTags'))->toBe([])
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

    throw_unless(is_array($screenshots), RuntimeException::class, 'Redirects screenshots must be an array.');
    throw_unless(is_array($screenshotEntries), RuntimeException::class, 'Redirects screenshot entries must be an array.');

    $requiredEntries = collect($screenshotEntries)
        ->filter(static fn (mixed $entry): bool => is_array($entry) && ($entry['required'] ?? null) === true);
    $fixtureEntries = collect($screenshotEntries)
        ->filter(static fn (mixed $entry): bool => is_array($entry) && isset($entry['fixtureKind']));

    expect($requiredEntries)->not->toBeEmpty()
        ->and(array_column($screenshots, 'path'))->toContain('docs/screenshots/url-manager-close-up.webp', ...$requiredEntries->map(
            static fn (array $entry): string => str_replace('packages/url-manager/', '', (string) $entry['screenshotPath']),
        )->values()->all())
        ->and($screenshotContract['package'] ?? null)->toBe('url-manager')
        ->and($screenshotContract['composerName'] ?? null)->toBe('capell-app/url-manager')
        ->and($screenshotContract['generatedFor'] ?? null)->toBe('shared-capell-screenshot-runner')
        ->and($screenshotContract['requiresInstalledPackage'] ?? null)->toBeTrue()
        ->and($screenshotContract['outputDirectory'] ?? null)->toBe('packages/url-manager/docs/screenshots')
        ->and($screenshotContract['requiredEvidencePolicy'] ?? null)->toBe('distinct-required-surfaces')
        ->and($screenshotContract['auditStatus'] ?? null)->toBe('authentic-installed-app-captured')
        ->and($requiredEntries->every(
            static fn (mixed $entry): bool => is_array($entry)
                && in_array($entry['evidenceKind'] ?? null, [
                    'installed-app-filament-capture',
                    'installed-app-http-capture',
                ], true),
        ))->toBeTrue()
        ->and($fixtureEntries)->not->toBeEmpty()
        ->and($fixtureEntries->every(
            static fn (mixed $entry): bool => is_array($entry)
                && ($entry['required'] ?? null) === isset($entry['closeUp'])
                && $entry['fixtureKind'] === (isset($entry['closeUp']) ? 'installed-app-disposable-seed' : 'documentation-outcome-fixture'),
        ))->toBeTrue()
        ->and(json_encode($screenshotContract, JSON_THROW_ON_ERROR))
        ->toContain('installed-app');

    $requiredPaths = [];
    foreach ($requiredEntries as $entry) {
        throw_unless(is_array($entry), RuntimeException::class, 'Redirects required entries must be arrays.');
        $path = $entry['screenshotPath'] ?? null;
        throw_unless(is_string($path), RuntimeException::class, 'Redirects required screenshot paths must be strings.');
        expect($path)->toStartWith('packages/url-manager/docs/screenshots/');
        $requiredPaths[] = substr($path, strlen('packages/url-manager/'));
    }

    $marketplacePaths = [];
    foreach ($screenshots as $screenshot) {
        throw_unless(is_array($screenshot), RuntimeException::class, 'Redirects screenshot entries must be arrays.');

        $path = $screenshot['path'] ?? null;

        throw_unless(is_string($path), RuntimeException::class, 'Redirects screenshot paths must be strings.');

        expect($screenshot)->toHaveKeys(['path', 'alt', 'caption'])
            ->and($screenshot['alt'])->toBeString()->not->toBeEmpty()
            ->and($screenshot['caption'])->toBeString()->not->toBeEmpty()
            ->and($path)->toStartWith('docs/screenshots/')
            ->and(file_exists(__DIR__ . '/../../' . $path))->toBeTrue();
        $marketplacePaths[] = $path;
    }

    sort($requiredPaths);
    sort($marketplacePaths);
    expect($marketplacePaths)->toBe($requiredPaths)
        ->and(array_unique($marketplacePaths))->toHaveCount(count($marketplacePaths));
});

it('declares and registers every migration file the package ships', function (): void {
    $shipped = collect(glob(dirname(__DIR__, 2) . '/database/migrations/*.php') ?: [])
        ->map(static fn (string $path): string => basename($path, '.php'))
        ->sort()
        ->values()
        ->all();

    $manifest = capell_json_file_array(dirname(__DIR__, 2) . '/capell.json');
    $contributions = data_get($manifest, 'contributes');
    $declared = [];

    foreach (is_array($contributions) ? $contributions : [] as $contribution) {
        if (is_array($contribution) && ($contribution['type'] ?? null) === 'migration') {
            $declared = $contribution['migrationFiles'] ?? [];
        }
    }

    $provider = new UrlManagerServiceProvider(app());
    $package = new Package;
    $provider->configurePackage($package);

    expect($declared)->toBe($shipped)
        ->and($package->migrationFileNames)->toBe($shipped);
});
