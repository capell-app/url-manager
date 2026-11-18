<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Page\DeletePageAction;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Data\RedirectDecisionData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Tests\Support\Filament\AdminSurfaceAssertions;
use Capell\UrlManager\Actions\BindRedirectRulesCsvUploadAction;
use Capell\UrlManager\Actions\BuildRedirectRulesCsvAction;
use Capell\UrlManager\Actions\BuildRedirectRulesCsvTemplateAction;
use Capell\UrlManager\Actions\DeleteRedirectRuleAction;
use Capell\UrlManager\Actions\ImportRedirectRulesAction;
use Capell\UrlManager\Actions\ParseRedirectRulesCsvAction;
use Capell\UrlManager\Actions\PreviewRedirectRulesImportAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Actions\ResolveRedirectRulesCsvContentsAction;
use Capell\UrlManager\Actions\SetRedirectRuleStatusAction;
use Capell\UrlManager\Actions\UpdateRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Filament\Pages\Tables\RedirectRulesTable;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Capell\UrlManager\Support\DeletePageRedirectDialog;
use Capell\UrlManager\Support\Redirects\UrlManagerRedirectResolver;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Field;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\assertDatabaseHas;

require_once dirname(__DIR__, 2) . '/Helpers.php';

it('creates and edits redirect rules through the admin action handlers', function (): void {
    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/legacy/',
        targetUrl: '/current/',
        statusCode: 301,
        notes: 'Imported from sitemap review.',
    ));

    expect(RedirectRule::query()->count())->toBe(1)
        ->and($redirectRule->source_url)->toBe('/legacy')
        ->and($redirectRule->target_url)->toBe('/current');

    UpdateRedirectRuleAction::run($redirectRule, new RedirectRuleData(
        sourceUrl: '/legacy-updated/',
        targetUrl: '/current-updated/',
        statusCode: 308,
        preserveQuery: false,
        notes: 'Updated after launch.',
    ));

    expect($redirectRule->refresh())
        ->source_url->toBe('/legacy-updated')
        ->target_url->toBe('/current-updated')
        ->status_code->toBe(308)
        ->preserve_query->toBeFalse();
});

it('imports and exports redirect rules through the admin header action handlers', function (): void {
    $csv = <<<'CSV'
source_url,target_url,status_code,match_type,status,preserve_query,notes
/old-one,/new-one,301,exact,active,1,One
/old-two,/new-two,308,exact,inactive,0,Two
CSV;

    $result = ImportRedirectRulesAction::run(ParseRedirectRulesCsvAction::run($csv));

    expect($result->imported)->toBe(2)
        ->and($result->skipped)->toBe(0)
        ->and(RedirectRule::query()->count())->toBe(2);

    assertDatabaseHas('url_manager_redirect_rules', [
        'source_url' => '/old-one',
        'target_url' => '/new-one',
    ]);

    $exportedRows = ParseRedirectRulesCsvAction::run(BuildRedirectRulesCsvAction::run());

    expect($exportedRows)
        ->toHaveCount(2)
        ->and($exportedRows[0]['source_url'])->toBe('/old-one')
        ->and($exportedRows[1]['source_url'])->toBe('/old-two');
});

it('previews redirect imports and exposes a CSV import template', function (): void {
    $csv = <<<'CSV'
source_url,target_url,status_code,match_type,status,preserve_query,notes
/valid,/target,301,exact,active,1,Valid
/self,/self,301,exact,active,1,Invalid
CSV;

    $result = PreviewRedirectRulesImportAction::run(ParseRedirectRulesCsvAction::run($csv));
    $template = BuildRedirectRulesCsvTemplateAction::run();

    expect($result->imported)->toBe(1)
        ->and($result->skipped)->toBe(1)
        ->and($result->errors[0])->toContain('A redirect cannot point to itself.')
        ->and($template)->toContain('source_url,target_url,site_id,language_id,status_code,match_type,status,priority,preserve_query,notes');
});

it('resolves redirect imports from uploaded files or pasted csv contents', function (): void {
    Storage::fake('local');
    $stagedPath = BindRedirectRulesCsvUploadAction::STAGING_DIRECTORY . '/sample.csv';
    Storage::disk('local')->put($stagedPath, "source_url,target_url\n/from-file,/target-file\n");

    $fromFile = ResolveRedirectRulesCsvContentsAction::run(BindRedirectRulesCsvUploadAction::run(['csv' => $stagedPath]));
    $fromInline = ResolveRedirectRulesCsvContentsAction::run([
        'csv' => '../../private.csv',
        'csv_contents' => "source_url,target_url\n/from-inline,/target-inline\n",
    ]);

    expect($fromFile)->toContain('/from-file')
        ->and($fromInline)->toContain('/from-inline')
        ->and($fromInline)->not->toContain('/from-file');
});

it('rejects redirect import files over the configured size limit', function (): void {
    Storage::fake('local');
    $stagedPath = BindRedirectRulesCsvUploadAction::STAGING_DIRECTORY . '/large.csv';
    Storage::disk('local')->put($stagedPath, str_repeat('a', 2049));

    ResolveRedirectRulesCsvContentsAction::run(BindRedirectRulesCsvUploadAction::run(['csv' => $stagedPath]), maxKilobytes: 1);
})->throws(ValidationException::class);

it('keeps redirect upload payloads available while a competing consumer holds the distributed lock', function (): void {
    Storage::fake('local');
    $stagedPath = BindRedirectRulesCsvUploadAction::STAGING_DIRECTORY . '/locked.csv';
    Storage::disk('local')->put($stagedPath, "source_url,target_url\n/locked,/target\n");

    $bound = BindRedirectRulesCsvUploadAction::run(['csv' => $stagedPath]);
    $token = $bound['csv'];
    throw_unless(is_string($token), RuntimeException::class, 'Expected a string redirect upload token.');

    $payloadKey = 'url-manager:redirect-import:' . $token;
    $lock = Cache::lock($payloadKey . ':consume-lock', 10);

    try {
        expect($lock->get())->toBeTrue()
            ->and(fn (): string => ResolveRedirectRulesCsvContentsAction::run($bound))
            ->toThrow(RuntimeException::class)
            ->and(Cache::has($payloadKey))->toBeTrue();
    } finally {
        $lock->release();
    }

    expect(ResolveRedirectRulesCsvContentsAction::run($bound))->toContain('/locked,/target')
        ->and(Cache::has($payloadKey))->toBeFalse();
});

it('rejects hostile and replayed redirect import upload tokens', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('private/redirects.csv', "source_url,target_url\n/private,/leak\n");

    expect(fn (): string => ResolveRedirectRulesCsvContentsAction::run(['csv' => '../../private/redirects.csv']))
        ->toThrow(RuntimeException::class);

    $stagedPath = BindRedirectRulesCsvUploadAction::STAGING_DIRECTORY . '/one-time.csv';
    Storage::disk('local')->put($stagedPath, "source_url,target_url\n/once,/used\n");
    $bound = BindRedirectRulesCsvUploadAction::run(['csv' => $stagedPath]);

    ResolveRedirectRulesCsvContentsAction::run($bound);

    expect(fn (): string => ResolveRedirectRulesCsvContentsAction::run($bound))
        ->toThrow(RuntimeException::class)
        ->and(Storage::disk('local')->exists('private/redirects.csv'))->toBeTrue();
});

it('activates disables and deletes redirect rules through admin action handlers', function (): void {
    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/legacy',
        targetUrl: '/current',
    ));

    $updated = SetRedirectRuleStatusAction::run($redirectRule, RedirectRuleStatus::Inactive);

    expect($updated)->toBe(1)
        ->and($redirectRule->refresh()->status)->toBe(RedirectRuleStatus::Inactive);

    $updated = SetRedirectRuleStatusAction::run(collect([$redirectRule]), RedirectRuleStatus::Active);

    expect($updated)->toBe(1)
        ->and($redirectRule->refresh()->status)->toBe(RedirectRuleStatus::Active);

    DeleteRedirectRuleAction::run($redirectRule);

    expect(RedirectRule::query()->count())->toBe(0);
});

it('guards url manager pages behind view or manage permissions', function (): void {
    expect(RedirectRulesPage::canAccess())->toBeFalse()
        ->and(NotFoundOpportunitiesPage::canAccess())->toBeFalse();

    Gate::define(
        UrlManagerPermission::ManageRedirectRules->value,
        static fn (?object $user = null): bool => true,
    );
    Gate::define(
        UrlManagerPermission::ViewNotFoundOpportunitiesPage->value,
        static fn (?object $user = null): bool => true,
    );

    expect(RedirectRulesPage::canAccess())->toBeTrue()
        ->and(NotFoundOpportunitiesPage::canAccess())->toBeTrue();
});

it('configures the redirect rules table with import export and lifecycle actions', function (): void {
    $table = RedirectRulesPage::table(Table::make(resolve(RedirectRulesPage::class)));
    $query = $table->getQuery();

    throw_unless($query instanceof Builder, RuntimeException::class, 'Expected redirect rules table to expose an Eloquent query.');

    expect(array_keys($table->getColumns()))
        ->toBe([
            'source_url',
            'target_url',
            'status_code',
            'match_type',
            'status',
            'priority',
            'hit_count',
            'last_hit_at',
        ])
        ->and(array_keys($table->getFilters()))
        ->toBe(['status'])
        ->and(urlManagerTableActionNames($table->getRecordActions()))
        ->toBe(['edit', 'activateRedirectRule', 'disableRedirectRule', 'delete'])
        ->and(urlManagerTableActionNames($table->getHeaderActions()))
        ->toBe([
            'create',
            'importRedirectRules',
            'exportRedirectRules',
            'downloadRedirectImportTemplate',
            'retryImportCacheInvalidation',
        ])
        ->and(urlManagerTableActionNames($table->getToolbarActions()))
        ->toBe(['activateRedirectRules', 'disableRedirectRules', 'deleteRedirectRules'])
        ->and($table->getDefaultSort($query, 'desc'))
        ->toBe('hit_count')
        ->and($table->getDefaultSortDirection())
        ->toBe('desc');
});

it('uses filter-safe empty-state copy when a status filter excludes an existing redirect', function (): void {
    test()->actingAs(urlManagerActor());
    $active = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/legacy',
        targetUrl: '/current',
        statusCode: 301,
        status: RedirectRuleStatus::Active,
    ));
    $table = RedirectRulesPage::table(Table::make(resolve(RedirectRulesPage::class)));
    $tableQuery = $table->getQuery();
    $statusFilter = $table->getFilters()['status'] ?? null;

    if (! $tableQuery instanceof Builder || ! $statusFilter instanceof SelectFilter) {
        throw new RuntimeException('Expected the redirect-rules table query and status filter.');
    }

    $visibleIds = (clone $tableQuery)->pluck('id')->all();
    $filteredQuery = $statusFilter->apply($tableQuery, ['value' => RedirectRuleStatus::Inactive->value]);

    expect($visibleIds)->toContain($active->getKey())
        ->and($filteredQuery->pluck('id')->all())->toBe([])
        ->and(RedirectRule::query()->count())->toBe(1)
        ->and($table->getEmptyStateHeading())->toBe('No redirect rules found')
        ->and($table->getEmptyStateDescription())
        ->toBe('No redirect rules match the current selection. Try adjusting your search or filters.');
});

it('normalizes redirect rule form state into typed data for table actions', function (): void {
    test()->actingAs(urlManagerActor());
    $site = Site::withoutEvents(fn (): Site => Site::factory()->create());
    $table = RedirectRulesTable::configure(AdminSurfaceAssertions::table());
    $create = collect($table->getHeaderActions())->first(fn (mixed $action): bool => $action instanceof CreateAction);
    throw_unless($create instanceof CreateAction, RuntimeException::class);

    $siteId = $site->getKey();
    throw_unless(is_int($siteId), RuntimeException::class);
    $data = $create->process(null, ['data' => [
        'source_url' => '/old',
        'target_url' => '/new',
        'site_id' => (string) $siteId,
        'language_id' => '',
        'status_code' => '308',
        'match_type' => RedirectMatchType::Prefix->value,
        'status' => RedirectRuleStatus::Inactive->value,
        'preserve_query' => false,
        'notes' => '  keep the query decision documented  ',
    ]]);

    $defaulted = $create->process(null, ['data' => [
        'source_url' => '/fallback',
        'target_url' => '/target',
        'status_code' => 'not-a-number',
        'notes' => '   ',
    ]]);

    throw_unless($data instanceof RedirectRule && $defaulted instanceof RedirectRule, RuntimeException::class);
    expect($data->source_url)->toBe('/old')
        ->and($data->site_id)->toBe($site->getKey())
        ->and($data->language_id)->toBeNull()
        ->and($data->status_code)->toBe(308)
        ->and($data->match_type)->toBe(RedirectMatchType::Prefix)
        ->and($data->status)->toBe(RedirectRuleStatus::Inactive)
        ->and($data->preserve_query)->toBeFalse()
        ->and($data->notes)->toBe('  keep the query decision documented  ')
        ->and($defaulted->status_code)->toBe(301)
        ->and($defaulted->match_type)->toBe(RedirectMatchType::Exact)
        ->and($defaulted->status)->toBe(RedirectRuleStatus::Active)
        ->and($defaulted->preserve_query)->toBeTrue()
        ->and($defaulted->notes)->toBeNull();
});

it('configures the not found opportunities table with conversion and triage actions', function (): void {
    $table = NotFoundOpportunitiesPage::table(Table::make(resolve(NotFoundOpportunitiesPage::class)));
    $query = $table->getQuery();

    throw_unless($query instanceof Builder, RuntimeException::class, 'Expected not found opportunities table to expose an Eloquent query.');

    expect(array_keys($table->getColumns()))
        ->toBe([
            'source_url',
            'suggested_target_url',
            'last_referrer_url',
            'status',
            'hit_count',
            'last_seen_at',
        ])
        ->and(array_keys($table->getFilters()))
        ->toBe(['status'])
        ->and(urlManagerTableActionNames($table->getRecordActions()))
        ->toBe(['convert_to_redirect', 'ignoreOpportunity', 'reopenOpportunity'])
        ->and(urlManagerTableActionNames($table->getHeaderActions()))
        ->toBe(['importSeoSuiteBrokenLinks', 'suggestTargets'])
        ->and(urlManagerTableActionNames($table->getToolbarActions()))
        ->toBe(['ignoreOpportunities', 'reopenOpportunities'])
        ->and($table->getDefaultSort($query, 'desc'))
        ->toBe('hit_count')
        ->and($table->getDefaultSortDirection())
        ->toBe('desc');
});

it('offers the SEO Checks broken-link import only when SEO Checks data exists and only to managers', function (): void {
    Schema::dropIfExists('broken_links');
    $headerAction = static function (): Action {
        $table = NotFoundOpportunitiesPage::table(Table::make(resolve(NotFoundOpportunitiesPage::class)));
        $action = collect($table->getHeaderActions())->first(
            static fn (mixed $action): bool => $action instanceof Action && $action->getName() === 'importSeoSuiteBrokenLinks',
        );
        assert($action instanceof Action);

        return $action;
    };

    // A view-only admin is refused; Filament also hides unauthorised actions.
    Gate::define(
        UrlManagerPermission::ViewNotFoundOpportunitiesPage->value,
        static fn (?object $user = null): bool => true,
    );

    expect($headerAction()->isAuthorized())->toBeFalse();

    Gate::define(
        UrlManagerPermission::ManageNotFoundOpportunities->value,
        static fn (?object $user = null): bool => true,
    );

    // A manager does not see it until SEO Checks has broken-link data.
    expect($headerAction()->isAuthorized())->toBeTrue()
        ->and($headerAction()->isVisible())->toBeFalse();

    Schema::create('broken_links', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('page_id')->nullable();
        $table->string('target_url');
        $table->integer('http_status')->nullable();
        $table->timestamps();
    });

    expect($headerAction()->isVisible())->toBeTrue();
});

it('shows the last referrer in the opportunities table with a tooltip and a placeholder for direct visits', function (): void {
    $withReferrer = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/from-a-link',
        referrerUrl: 'https://partner.example/resources/a-very-long-page-name-that-needs-truncating-in-the-table',
    ));
    $direct = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/typed-in'));
    $table = NotFoundOpportunitiesPage::table(Table::make(resolve(NotFoundOpportunitiesPage::class)));
    $column = $table->getColumns()['last_referrer_url'] ?? null;
    assert($column instanceof TextColumn);
    $formatted = $column->record($withReferrer)->formatState('https://partner.example/resources/a-very-long-page');
    assert(is_string($formatted));

    expect($column->isSearchable())->toBeTrue()
        ->and($column->record($withReferrer)->getTooltip())->toBe('https://partner.example/resources/a-very-long-page-name-that-needs-truncating-in-the-table')
        ->and($column->record($direct)->getTooltip())->toBeNull()
        ->and($column->record($direct)->getPlaceholder())->toBe('No referrer')
        ->and($formatted)->toBe('partner.example/resources/a-...')
        ->and($column->getCopyableState('https://partner.example/resources/a-very-long-page'))->toBe('https://partner.example/resources/a-very-long-page');
});

it('uses clear copy for an initially empty not found opportunities table', function (): void {
    $table = NotFoundOpportunitiesPage::table(Table::make(resolve(NotFoundOpportunitiesPage::class)));
    $query = $table->getQuery();

    throw_unless($query instanceof Builder, RuntimeException::class, 'Expected not found opportunities table to expose an Eloquent query.');

    expect($query->count())->toBe(0)
        ->and($table->getEmptyStateHeading())->toBe(__('capell-url-manager::generic.not_found_opportunities_empty'))
        ->and($table->getEmptyStateDescription())
        ->toBe(__('capell-url-manager::generic.not_found_opportunities_empty_description'));
});

it('uses the same clear copy when global search excludes an existing opportunity', function (): void {
    auth()->setUser(urlManagerActor());
    $opportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/missing-from-search',
        suggestedTargetUrl: '/current',
    ));
    $page = resolve(NotFoundOpportunitiesPage::class);
    $page->tableSearch = 'not-present';

    $table = NotFoundOpportunitiesPage::table(Table::make($page));
    new ReflectionProperty($page, 'table')->setValue($page, $table);
    $query = $table->getQuery();

    throw_unless($query instanceof Builder, RuntimeException::class, 'Expected not found opportunities table to expose an Eloquent query.');

    /** @var Builder<NotFoundOpportunity> $noMatchQuery */
    $noMatchQuery = $page->getFilteredTableQuery();
    $page->tableSearch = 'missing-from-search';
    /** @var Builder<NotFoundOpportunity> $matchQuery */
    $matchQuery = $page->getFilteredTableQuery();

    expect($matchQuery->pluck('id')->all())->toContain($opportunity->getKey())
        ->and($noMatchQuery->pluck('id')->all())->not->toContain($opportunity->getKey())
        ->and($noMatchQuery->count())->toBe(0)
        ->and(NotFoundOpportunity::query()->count())->toBe(1)
        ->and($table->getEmptyStateHeading())->toBe(__('capell-url-manager::generic.not_found_opportunities_empty'))
        ->and($table->getEmptyStateDescription())
        ->toBe(__('capell-url-manager::generic.not_found_opportunities_empty_description'));
});

it('registers installed package admin pages and frontend redirect resolver behavior', function (): void {
    app()->singleton(ExtensionPageRegistry::class, fn (): ExtensionPageRegistry => new ExtensionPageRegistry);
    app()->instance(CapellAdminManager::class, app()->make(CapellAdminManager::class));
    app()->bind(RedirectResolver::class, fn (): RedirectResolver => new class implements RedirectResolver
    {
        public function resolve(Site $site, Language $language, string $url, ?int $pageId = null, ?PageUrl $pageUrl = null): ?RedirectDecisionData
        {
            return null;
        }
    });

    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    app()->register(UrlManagerServiceProvider::class, force: true);

    $extensionPages = collect(resolve(ExtensionPageRegistry::class)->entries())
        ->pluck('page');

    expect($extensionPages)
        ->toContain(RedirectRulesPage::class)
        ->toContain(NotFoundOpportunitiesPage::class)
        ->and(app()->get(RedirectResolver::class))->toBeInstanceOf(UrlManagerRedirectResolver::class);

    RedirectRule::query()->create([
        'site_id' => 1,
        'language_id' => 1,
        'source_url' => '/moved',
        'source_hash' => hash('sha256', '/moved'),
        'target_url' => '/settled',
        'target_hash' => hash('sha256', '/settled'),
        'status_code' => 302,
        'match_type' => 'exact',
        'status' => 'active',
        'preserve_query' => true,
    ]);

    app()->instance('request', Request::create('/moved?campaign=spring', Symfony\Component\HttpFoundation\Request::METHOD_GET));

    $decision = resolve(RedirectResolver::class)->resolve(
        site: urlManagerFilamentTestSite(),
        language: urlManagerFilamentTestLanguage(),
        url: '/moved',
    );

    expect($decision?->targetUrl)->toBe('/settled?campaign=spring')
        ->and($decision?->statusCode)->toBe(302);
});

it('registers frontend not-found capture middleware through the installed package provider', function (): void {
    app()->singleton(
        FrontendRouteMiddlewareRegistry::class,
        fn (): FrontendRouteMiddlewareRegistry => new FrontendRouteMiddlewareRegistry,
    );

    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    app()->register(UrlManagerServiceProvider::class, force: true);

    $middleware = resolve(FrontendRouteMiddlewareRegistry::class)->all();
    $recordNotFoundPosition = array_search(RecordNotFoundOpportunityMiddleware::class, $middleware, true);
    $serveGonePosition = array_search(ServeGoneRedirectRuleMiddleware::class, $middleware, true);
    $frontendResolvePosition = array_search('frontend.resolve', $middleware, true);

    if (! is_int($recordNotFoundPosition) || ! is_int($serveGonePosition) || ! is_int($frontendResolvePosition)) {
        throw new RuntimeException('Expected Redirects and frontend middleware registrations.');
    }

    expect($recordNotFoundPosition)
        ->toBeLessThan($serveGonePosition)
        ->and($serveGonePosition)
        ->toBeLessThan($frontendResolvePosition);
});

function urlManagerFilamentTestSite(): Site
{
    $site = new Site;
    $site->forceFill(['id' => 1]);

    return $site;
}

function urlManagerFilamentTestLanguage(): Language
{
    $language = new Language;
    $language->forceFill(['id' => 1]);

    return $language;
}

/**
 * @param  array<int|string, mixed>  $actions
 * @return array<int, string>
 */
function urlManagerTableActionNames(array $actions): array
{
    return collect($actions)
        ->flatMap(function (mixed $action): array {
            if (is_object($action) && method_exists($action, 'getFlatActions')) {
                return array_values(array_map(
                    static fn (mixed $nestedAction): string => is_object($nestedAction) && method_exists($nestedAction, 'getName')
                        ? (string) $nestedAction->getName()
                        : '',
                    $action->getFlatActions(),
                ));
            }

            return is_object($action) && method_exists($action, 'getName') ? [(string) $action->getName()] : [];
        })
        ->filter(static fn (string $name): bool => $name !== '')
        ->values()
        ->all();
}

it('shows a site-scoped editor only the redirect rules of their own sites and never the all-sites rules', function (): void {
    $own = Site::withoutEvents(fn (): Site => Site::factory()->create());
    $other = Site::withoutEvents(fn (): Site => Site::factory()->create());
    $ownId = $own->getKey();
    $otherId = $other->getKey();
    throw_unless(is_int($ownId) && is_int($otherId), RuntimeException::class);
    $ownRule = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/own', targetUrl: '/a', siteId: $ownId));
    $otherRule = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/other', targetUrl: '/b', siteId: $otherId));
    $globalRule = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/global', targetUrl: '/c'));
    $query = static function (): array {
        $tableQuery = RedirectRulesPage::table(Table::make(resolve(RedirectRulesPage::class)))->getQuery();

        return $tableQuery instanceof Builder ? $tableQuery->pluck('id')->all() : [];
    };

    test()->actingAs(urlManagerActor([$ownId]));
    $scoped = $query();

    test()->actingAs(urlManagerActor());
    $everything = $query();

    expect($scoped)->toBe([$ownRule->getKey()])
        ->and($everything)->toContain($ownRule->getKey(), $otherRule->getKey(), $globalRule->getKey());
});

it('asks where visitors of a deleted page should go in the page delete dialog', function (): void {
    $action = DeletePageAction::make('delete');
    DeletePageRedirectDialog::configure($action);

    $schema = $action->getSchema(Filament\Schemas\Schema::make(resolve(RedirectRulesPage::class)));
    $names = collect($schema?->getComponents() ?? [])->map(fn (mixed $component): ?string => $component instanceof Field ? $component->getName() : null)->all();

    expect($names)->toBe(['redirect_target']);
});
