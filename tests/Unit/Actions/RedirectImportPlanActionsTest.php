<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\ApplyRedirectImportPlanAction;
use Capell\UrlManager\Actions\BuildRedirectImportPlanAction;
use Capell\UrlManager\Actions\DeleteRedirectRuleAction;
use Capell\UrlManager\Actions\ImportRedirectRulesAction;
use Capell\UrlManager\Actions\PreviewRedirectRulesImportAction;
use Capell\UrlManager\Actions\RetryRedirectImportCacheInvalidationAction;
use Capell\UrlManager\Actions\SetRedirectRuleStatusAction;
use Capell\UrlManager\Actions\UpdateRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\PlannedRedirectImportRowData;
use Capell\UrlManager\Data\RedirectImportPlanData;
use Capell\UrlManager\Data\RedirectImportReceiptData;
use Capell\UrlManager\Data\RedirectImportRowData;
use Capell\UrlManager\Data\RedirectImportSourceData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('preserves the public redirect import row constructor contract', function (): void {
    $row = new RedirectImportRowData(
        sourceUrl: '/legacy',
        targetUrl: '/current',
        siteId: 1,
        languageId: 1,
        statusCode: 308,
        matchType: 'prefix',
        status: 'inactive',
        preserveQuery: false,
        notes: 'Compatibility row.',
    );

    expect($row->sourceUrl)->toBe('/legacy')
        ->and($row->matchType)->toBe('prefix')
        ->and($row->status)->toBe('inactive')
        ->and($row->preserveQuery)->toBeFalse();
});

it('does not turn database failures into row validation errors', function (): void {
    $hasThrown = false;
    DB::connection()->beforeExecuting(static function (string $query) use (&$hasThrown): void {
        if (! $hasThrown && str_contains($query, 'url_manager_redirect_rules')) {
            $hasThrown = true;
            throw new RuntimeException('Synthetic database failure.');
        }
    });

    expect(fn (): RedirectImportPlanData => BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/database-failure', 'target_url' => '/target'],
    ])))->toThrow(RuntimeException::class, 'Synthetic database failure.');
});

it('builds one typed plan used consistently by preview and apply', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/existing',
        targetUrl: '/old-target',
        siteId: 1,
        languageId: 1,
    ));

    $source = new RedirectImportSourceData([
        [
            'source_url' => '/new/',
            'target_url' => '/current/',
            'site_id' => 1,
            'language_id' => 1,
            'preserve_query' => 'false',
        ],
        [
            'source_url' => '/existing',
            'target_url' => '/new-target',
            'site_id' => 1,
            'language_id' => 1,
        ],
    ]);

    $plan = BuildRedirectImportPlanAction::run($source);
    $preview = PreviewRedirectRulesImportAction::run($source->rows);
    $receipt = ApplyRedirectImportPlanAction::run($plan);
    $legacyImport = ImportRedirectRulesAction::run([
        [
            'source_url' => '/legacy-adapter',
            'target_url' => '/adapter-target',
        ],
    ]);

    expect($plan->errors)->toBe([])
        ->and($plan->rows)->toHaveCount(2)
        ->and($plan->rows[0]->sourceUrl)->toBe('/new')
        ->and($plan->rows[0]->targetUrl)->toBe('/current')
        ->and($plan->rows[0]->preserveQuery)->toBeFalse()
        ->and($plan->createRowNumbers)->toBe([1])
        ->and($plan->updateRowNumbers)->toBe([2])
        ->and($plan->conflictRowNumbers)->toBe([])
        ->and($plan->siteIds)->toBe([1])
        ->and($plan->languageIds)->toBe([1])
        ->and($preview->imported)->toBe(2)
        ->and($preview->skipped)->toBe(0)
        ->and($receipt->created)->toBe(1)
        ->and($receipt->updated)->toBe(1)
        ->and($receipt->conflicts)->toBe(0)
        ->and($legacyImport->imported)->toBe(1)
        ->and(RedirectRule::query()->where('source_url', '/new')->value('target_url'))->toBe('/current')
        ->and(RedirectRule::query()->where('source_url', '/existing')->value('target_url'))->toBe('/new-target');
});

it('rejects source drift and normalized plan tampering before writing', function (): void {
    $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/old', 'target_url' => '/new'],
    ]));

    $driftedSourcePlan = copyRedirectImportPlan(
        $plan,
        source: new RedirectImportSourceData([
            ['source_url' => '/old', 'target_url' => '/drifted'],
        ]),
    );
    $tamperedRow = new PlannedRedirectImportRowData(
        rowNumber: 1,
        sourceUrl: '/old',
        targetUrl: '/tampered',
        statusCode: 301,
        matchType: RedirectMatchType::Exact,
    );
    $tamperedPlan = copyRedirectImportPlan($plan, rows: [$tamperedRow]);

    expect(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($driftedSourcePlan))
        ->toThrow(InvalidArgumentException::class, 'The redirect import source changed after the plan was built.')
        ->and(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($tamperedPlan))
        ->toThrow(InvalidArgumentException::class, 'The redirect import plan was changed after validation.')
        ->and(RedirectRule::query()->count())->toBe(0);
});

it('rolls back every row when a later write fails', function (): void {
    Event::fake([KeyWritten::class]);

    $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/first', 'target_url' => '/one'],
        ['source_url' => '/later-failure', 'target_url' => '/two'],
    ]));

    RedirectRule::creating(static function (RedirectRule $redirectRule): void {
        if ($redirectRule->source_url === '/later-failure') {
            throw new RuntimeException('Synthetic later write failure.');
        }
    });

    expect(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($plan))
        ->toThrow(RuntimeException::class, 'Synthetic later write failure.')
        ->and(RedirectRule::query()->count())->toBe(0);
    Event::assertNotDispatched(KeyWritten::class);
});

it('classifies duplicate and competing rows as conflicts and refuses the atomic apply', function (): void {
    $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/duplicate', 'target_url' => '/same'],
        ['source_url' => '/duplicate', 'target_url' => '/same'],
        ['source_url' => '/duplicate', 'target_url' => '/different'],
    ]));

    expect($plan->createRowNumbers)->toBe([1])
        ->and($plan->conflictRowNumbers)->toBe([2, 3])
        ->and($plan->errors)->toHaveCount(2)
        ->and($plan->errors[0])->toContain('duplicates row 1')
        ->and($plan->errors[1])->toContain('competes with row 1')
        ->and(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($plan))
        ->toThrow(InvalidArgumentException::class, 'The redirect import plan contains validation errors.')
        ->and(RedirectRule::query()->count())->toBe(0);
});

it('rejects planned loops and unsafe absolute hosts before apply', function (): void {
    config([
        'app.url' => 'https://capell.test',
        'capell-url-manager.redirects.absolute_target_allowed_hosts' => [],
    ]);

    $loopPlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/a', 'target_url' => '/b'],
        ['source_url' => '/b', 'target_url' => '/a'],
    ]));
    $unsafeHostPlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/legacy', 'target_url' => 'https://evil.example/phishing'],
    ]));

    expect($loopPlan->errors)->not->toBeEmpty()
        ->and(implode(' ', $loopPlan->errors))->toContain('redirect loop or chain cycle')
        ->and($unsafeHostPlan->errors)->toHaveCount(1)
        ->and($unsafeHostPlan->errors[0])->toContain('Absolute redirect targets to evil.example are not allowed.')
        ->and(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($loopPlan))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($unsafeHostPlan))
        ->toThrow(InvalidArgumentException::class)
        ->and(RedirectRule::query()->count())->toBe(0);
});

it('rejects loops formed through global and runtime-specific precedence', function (): void {
    $globalAndSitePlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/global-site-a', 'target_url' => '/global-site-b'],
        ['source_url' => '/global-site-b', 'target_url' => '/global-site-a', 'site_id' => 1],
    ]));
    $globalAndLanguagePlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/global-language-a', 'target_url' => '/global-language-b'],
        ['source_url' => '/global-language-b', 'target_url' => '/global-language-a', 'language_id' => 1],
    ]));

    expect($globalAndSitePlan->invalidRowNumbers)->toBe([1, 2])
        ->and(implode(' ', $globalAndSitePlan->errors))->toContain('redirect loop or chain cycle')
        ->and($globalAndLanguagePlan->invalidRowNumbers)->toBe([1, 2])
        ->and(implode(' ', $globalAndLanguagePlan->errors))->toContain('redirect loop or chain cycle');
});

it('revalidates disjoint plans under the import mutex before either can complete a cycle', function (): void {
    // Deterministic interleaving: both plans are built from the same empty
    // snapshot, then the mutex serializes A before B. B must re-plan against A.
    $globalPlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/mutex-a', 'target_url' => '/mutex-b'],
    ]));
    $sitePlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/mutex-b', 'target_url' => '/mutex-a', 'site_id' => 1],
    ]));

    ApplyRedirectImportPlanAction::run($globalPlan);

    expect(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($sitePlan))
        ->toThrow(InvalidArgumentException::class, 'The redirect import plan contains validation errors.')
        ->and(RedirectRule::query()->pluck('source_url')->all())->toBe(['/mutex-a']);
});

it('serializes typed apply against legacy upsert and prevents a cross-key cycle', function (): void {
    config(['capell-url-manager.import.lock_wait_seconds' => 1]);
    $typedPlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/typed-a', 'target_url' => '/legacy-b'],
    ]));
    $heldLock = Cache::lock(RedirectGraphMutationMutex::KEY, 60);

    try {
        expect($heldLock->get())->toBeTrue();

        $blockedLegacyResult = ImportRedirectRulesAction::run([
            ['source_url' => '/legacy-b', 'target_url' => '/typed-a', 'site_id' => 1],
        ]);

        expect($blockedLegacyResult->imported)->toBe(0)
            ->and($blockedLegacyResult->skipped)->toBe(1)
            ->and(RedirectRule::query()->count())->toBe(0);
    } finally {
        $heldLock->release();
    }

    $legacyResult = ImportRedirectRulesAction::run([
        ['source_url' => '/legacy-b', 'target_url' => '/typed-a', 'site_id' => 1],
    ]);

    expect($legacyResult->imported)->toBe(1)
        ->and(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($typedPlan))
        ->toThrow(InvalidArgumentException::class, 'The redirect import plan contains validation errors.')
        ->and(RedirectRule::query()->pluck('source_url')->all())->toBe(['/legacy-b']);
});

it('serializes competing nullable-scope plans and rejects the stale apply', function (): void {
    $firstPlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/competing', 'target_url' => '/first'],
    ]));
    $secondPlan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/competing', 'target_url' => '/second'],
    ]));

    ApplyRedirectImportPlanAction::run($firstPlan);

    expect(fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($secondPlan))
        ->toThrow(InvalidArgumentException::class, 'Redirect rules changed after the import plan was built.')
        ->and(RedirectRule::query()->where('source_url', '/competing')->count())->toBe(1)
        ->and(RedirectRule::query()->where('source_url', '/competing')->value('target_url'))->toBe('/first');
});

it('validates positive existing site and language scopes with preview parity', function (): void {
    $source = new RedirectImportSourceData([
        ['source_url' => '/bad-site-zero', 'target_url' => '/target', 'site_id' => 0],
        ['source_url' => '/bad-site-missing', 'target_url' => '/target', 'site_id' => 999],
        ['source_url' => '/bad-language-negative', 'target_url' => '/target', 'language_id' => -1],
        ['source_url' => '/bad-language-missing', 'target_url' => '/target', 'language_id' => 999],
        ['source_url' => '/valid-scope', 'target_url' => '/target', 'site_id' => 1, 'language_id' => 1],
    ]);
    $plan = BuildRedirectImportPlanAction::run($source);
    $preview = PreviewRedirectRulesImportAction::run($source->rows);

    expect($plan->invalidRowNumbers)->toBe([1, 2, 3, 4])
        ->and($plan->siteIds)->toBe([1])
        ->and($plan->languageIds)->toBe([1])
        ->and($preview->imported)->toBe(1)
        ->and($preview->skipped)->toBe(4)
        ->and($preview->errors)->toBe($plan->errors)
        ->and(implode(' ', $plan->errors))->toContain('must identify an existing record');
});

it('enforces nullable redirect scope uniqueness in the database', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/database-unique',
        targetUrl: '/first',
    ));

    expect(fn (): bool => DB::table('url_manager_redirect_rules')->insert([
        'site_id' => null,
        'site_scope_key' => 0,
        'language_id' => null,
        'language_scope_key' => 0,
        'source_url' => '/database-unique',
        'source_hash' => hash('sha256', '/database-unique'),
        'target_url' => '/second',
        'target_hash' => hash('sha256', '/second'),
        'status_code' => 301,
        'match_type' => 'exact',
        'status' => 'active',
        'priority' => 0,
        'preserve_query' => true,
        'hit_count' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('preserves sequential last-row-wins behavior in the legacy import adapter', function (): void {
    $result = ImportRedirectRulesAction::run([
        ['source_url' => '/legacy-duplicate', 'target_url' => '/first'],
        ['source_url' => '/legacy-duplicate', 'target_url' => '/last'],
    ]);

    expect($result->imported)->toBe(2)
        ->and($result->skipped)->toBe(0)
        ->and(RedirectRule::query()->where('source_url', '/legacy-duplicate')->count())->toBe(1)
        ->and(RedirectRule::query()->where('source_url', '/legacy-duplicate')->value('target_url'))->toBe('/last');
});

it('continues the legacy import after a middle persistence failure', function (): void {
    RedirectRule::creating(static function (RedirectRule $redirectRule): void {
        if ($redirectRule->source_url === '/legacy-failure') {
            throw new RuntimeException('Synthetic legacy persistence failure.');
        }
    });

    $result = ImportRedirectRulesAction::run([
        ['source_url' => '/legacy-before', 'target_url' => '/first'],
        ['source_url' => '/legacy-failure', 'target_url' => '/failed'],
        ['source_url' => '/legacy-after', 'target_url' => '/last'],
    ]);

    expect($result->imported)->toBe(2)
        ->and($result->skipped)->toBe(1)
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0])->toContain('Row 2: Synthetic legacy persistence failure.')
        ->and(RedirectRule::query()->pluck('source_url')->all())->toBe([
            '/legacy-before',
            '/legacy-after',
        ]);
});

it('imports normalized 410 rows without targets and invalidates runtime cache once', function (): void {
    Event::fake([KeyWritten::class]);

    $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        [
            'source_url' => '/retired/',
            'target_url' => 'ignored-for-gone',
            'status_code' => 410,
            'match_type' => 'exact',
            'preserve_query' => false,
        ],
        [
            'source_url' => '/legacy',
            'target_url' => '/current',
            'status_code' => 308,
        ],
    ]));
    $receipt = ApplyRedirectImportPlanAction::run($plan);

    Event::assertDispatchedTimes(KeyWritten::class, 1);
    expect($receipt->created)->toBe(2)
        ->and($receipt->updated)->toBe(0)
        ->and(RedirectRule::query()->where('source_url', '/retired')->value('target_url'))->toBe('')
        ->and(RedirectRule::query()->where('source_url', '/retired')->value('status_code'))->toBe(410);
});

it('returns a pending receipt when cache invalidation fails and retries it explicitly', function (): void {
    $shouldFail = true;
    Event::listen(KeyWritten::class, static function (KeyWritten $event) use (&$shouldFail): void {
        if (
            $shouldFail
            && $event->key === 'capell-url-manager.redirects.runtime-cache-version'
        ) {
            $shouldFail = false;
            throw new RuntimeException('Synthetic cache invalidation failure.');
        }
    });
    $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/cache-pending', 'target_url' => '/target'],
    ]));

    $receipt = ApplyRedirectImportPlanAction::run($plan);
    $retriedReceipt = RetryRedirectImportCacheInvalidationAction::run($receipt);

    expect($receipt->created)->toBe(1)
        ->and($receipt->runtimeCacheInvalidated)->toBeFalse()
        ->and($receipt->runtimeCacheInvalidationPending)->toBeTrue()
        ->and(RedirectRule::query()->where('source_url', '/cache-pending')->exists())->toBeTrue()
        ->and($retriedReceipt->runtimeCacheInvalidated)->toBeTrue()
        ->and($retriedReceipt->runtimeCacheInvalidationPending)->toBeFalse();
});

it('rejects every graph writer at the shared mutex boundary during an ambient transaction', function (): void {
    $existingRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/existing-ambient',
        targetUrl: '/original',
    ));
    $deletableRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/delete-ambient',
        targetUrl: '/original',
    ));
    $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
        ['source_url' => '/ambient', 'target_url' => '/target'],
    ]));
    Event::fake([KeyWritten::class]);

    /** @var array<string, mixed> $observerConfig */
    $observerConfig = config('database.connections.sqlite');
    config(['database.connections.url_manager_observer' => $observerConfig]);
    DB::purge('url_manager_observer');
    $observer = DB::connection('url_manager_observer');
    $observer->select('select 1');

    DB::beginTransaction();

    try {
        /** @var array<string, Closure(): mixed> $writers */
        $writers = [
            'typed apply' => fn (): RedirectImportReceiptData => ApplyRedirectImportPlanAction::run($plan),
            'upsert' => fn (): RedirectRule => UpsertRedirectRuleAction::run(new RedirectRuleData(
                sourceUrl: '/upsert-ambient',
                targetUrl: '/target',
            )),
            'update' => fn (): RedirectRule => UpdateRedirectRuleAction::run(
                $existingRule,
                new RedirectRuleData(
                    sourceUrl: '/existing-ambient',
                    targetUrl: '/changed',
                ),
            ),
            'status' => fn (): int => SetRedirectRuleStatusAction::run(
                $existingRule,
                RedirectRuleStatus::Inactive,
            ),
            'delete' => function () use ($deletableRule): null {
                DeleteRedirectRuleAction::run($deletableRule);

                return null;
            },
        ];

        foreach ($writers as $writer) {
            expect($writer)->toThrow(
                InvalidArgumentException::class,
                'Redirect rules cannot be changed inside an existing database transaction.',
            );
        }

        $legacyResult = ImportRedirectRulesAction::run([
            ['source_url' => '/legacy-ambient', 'target_url' => '/target'],
        ]);
        $contenderLock = Cache::lock(RedirectGraphMutationMutex::KEY, 60);

        try {
            expect($legacyResult->imported)->toBe(0)
                ->and($legacyResult->skipped)->toBe(1)
                ->and($legacyResult->errors)->toBe([
                    'Row 1: Redirect rules cannot be changed inside an existing database transaction.',
                ])
                ->and($contenderLock->get())->toBeTrue()
                ->and($observer->table('url_manager_redirect_rules')->orderBy('source_url')->pluck('source_url')->all())
                ->toBe(['/delete-ambient', '/existing-ambient'])
                ->and($observer->table('url_manager_redirect_rules')->where('source_url', '/existing-ambient')->value('target_url'))
                ->toBe('/original')
                ->and($observer->table('url_manager_redirect_rules')->where('source_url', '/existing-ambient')->value('status'))
                ->toBe(RedirectRuleStatus::Active->value)
                ->and(RedirectRule::query()->whereIn('source_url', [
                    '/ambient',
                    '/upsert-ambient',
                    '/legacy-ambient',
                ])->count())->toBe(0)
                ->and(RedirectRule::query()->where('source_url', '/delete-ambient')->exists())->toBeTrue();

            Event::assertNotDispatched(KeyWritten::class);
        } finally {
            $contenderLock->release();
        }
    } finally {
        DB::rollBack();
        DB::purge('url_manager_observer');
    }
});

/**
 * @param  list<PlannedRedirectImportRowData>|null  $rows
 */
function copyRedirectImportPlan(
    RedirectImportPlanData $plan,
    ?RedirectImportSourceData $source = null,
    ?array $rows = null,
): RedirectImportPlanData {
    return new RedirectImportPlanData(
        source: $source ?? $plan->source,
        rows: $rows ?? $plan->rows,
        errors: $plan->errors,
        sourceDigest: $plan->sourceDigest,
        planDigest: $plan->planDigest,
        siteIds: $plan->siteIds,
        languageIds: $plan->languageIds,
        createRowNumbers: $plan->createRowNumbers,
        updateRowNumbers: $plan->updateRowNumbers,
        conflictRowNumbers: $plan->conflictRowNumbers,
        invalidRowNumbers: $plan->invalidRowNumbers,
        totalRows: $plan->totalRows,
    );
}
