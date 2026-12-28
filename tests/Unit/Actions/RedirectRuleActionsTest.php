<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\BuildCanonicalUrlAction;
use Capell\UrlManager\Actions\CountRedirectRegexRulesBeyondLimitAction;
use Capell\UrlManager\Actions\ExportRedirectRulesAction;
use Capell\UrlManager\Actions\ImportRedirectRulesAction;
use Capell\UrlManager\Actions\InvalidateRedirectRuleRuntimeCacheAction;
use Capell\UrlManager\Actions\ParseRedirectRulesCsvAction;
use Capell\UrlManager\Actions\PreviewRedirectRulesImportAction;
use Capell\UrlManager\Actions\PruneNotFoundOpportunitiesAction;
use Capell\UrlManager\Actions\PruneRedirectHitsAction;
use Capell\UrlManager\Actions\RecordChangedUrlRedirectAction;
use Capell\UrlManager\Actions\RecordRedirectHitAction;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Actions\SetRedirectRuleStatusAction;
use Capell\UrlManager\Actions\UpdateRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\ChangedUrlRedirectData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Health\UrlManagerHealthCheck;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectHit;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

it('upserts and resolves an exact redirect rule with hit tracking', function (): void {
    config(['capell-url-manager.hit_recording.defer' => false]);

    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/old-page/',
        targetUrl: '/new-page/',
    ));

    $resolution = ResolveRedirectRuleAction::run('/old-page');

    expect($redirectRule)->toBeInstanceOf(RedirectRule::class)
        ->and($redirectRule->source_url)->toBe('/old-page')
        ->and($redirectRule->target_url)->toBe('/new-page')
        ->and($resolution?->targetUrl)->toBe('/new-page')
        ->and($resolution?->statusCode)->toBe(301)
        ->and(RedirectHit::query()->count())->toBe(1)
        ->and($redirectRule->fresh()?->hit_count)->toBe(1);
});

it('normalizes exact redirect matches without query strings or case drift', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/Old-Page/',
        targetUrl: '/New-Page/',
    ));

    $resolution = ResolveRedirectRuleAction::run('/old-page?utm_source=test', recordHit: false);

    expect($resolution?->sourceUrl)->toBe('/old-page')
        ->and($resolution?->targetUrl)->toBe('/new-page');
});

it('resolves the most specific prefix redirect rule', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/docs',
        targetUrl: '/resources',
        matchType: RedirectMatchType::Prefix,
    ));

    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/docs/guides',
        targetUrl: '/learn/guides',
        matchType: RedirectMatchType::Prefix,
    ));

    $resolution = ResolveRedirectRuleAction::run('/docs/guides/install', recordHit: false);

    expect($resolution?->targetUrl)->toBe('/learn/guides/install')
        ->and($resolution?->matchType)->toBe(RedirectMatchType::Prefix);
});

it('supports managed 410 gone rules without requiring redirect targets', function (): void {
    config(['capell-url-manager.hit_recording.defer' => false]);

    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/removed-page',
        targetUrl: '',
        statusCode: 410,
    ));

    $resolution = ResolveRedirectRuleAction::run('/removed-page', recordHit: false, statusCode: 410);
    $redirectResolution = ResolveRedirectRuleAction::run('/removed-page', recordHit: false, statusCode: 301);

    expect($redirectRule->source_url)->toBe('/removed-page')
        ->and($redirectRule->target_url)->toBe('')
        ->and($redirectRule->status_code)->toBe(410)
        ->and($resolution?->statusCode)->toBe(410)
        ->and($resolution?->targetUrl)->toBe('')
        ->and($redirectResolution)->toBeNull();
});

it('keeps the address of a page that is gone as the target, also when the same redirect is imported again', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/hello', targetUrl: '', statusCode: 410));

    $import = static fn (): RedirectRule => UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/2020/hello', targetUrl: '/hello'), replaceExisting: false);
    $first = $import();

    expect($first->target_url)->toBe('/hello')
        ->and($import()->getKey())->toBe($first->getKey());
});

it('uses redirect priority when prefix rules overlap', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/docs',
        targetUrl: '/resources',
        matchType: RedirectMatchType::Prefix,
        priority: 10,
    ));

    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/docs/guides',
        targetUrl: '/learn/guides',
        matchType: RedirectMatchType::Prefix,
        priority: 0,
    ));

    $resolution = ResolveRedirectRuleAction::run('/docs/guides/install', recordHit: false);

    expect($resolution?->targetUrl)->toBe('/resources/guides/install');
});

it('rejects absolute redirect targets outside the configured host allowlist', function (): void {
    config([
        'app.url' => 'https://capell.test',
        'capell-url-manager.redirects.absolute_target_allowed_hosts' => ['trusted.example'],
    ]);

    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/legacy',
        targetUrl: 'https://evil.example/phishing',
    ));
})->throws(InvalidArgumentException::class, 'Absolute redirect targets to evil.example are not allowed.');

it('allows app and configured host absolute redirect targets', function (): void {
    config([
        'app.url' => 'https://capell.test',
        'capell-url-manager.redirects.absolute_target_allowed_hosts' => ['trusted.example'],
    ]);

    $appRedirect = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/app-target',
        targetUrl: 'https://capell.test/current',
    ));

    $trustedRedirect = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/trusted-target',
        targetUrl: 'https://trusted.example/current',
    ));

    expect($appRedirect->target_url)->toBe('https://capell.test/current')
        ->and($trustedRedirect->target_url)->toBe('https://trusted.example/current');
});

it('applies open-redirect protection when updating existing redirect rules', function (): void {
    config([
        'app.url' => 'https://capell.test',
        'capell-url-manager.redirects.absolute_target_allowed_hosts' => [],
    ]);

    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/legacy',
        targetUrl: '/current',
    ));

    UpdateRedirectRuleAction::run($redirectRule, new RedirectRuleData(
        sourceUrl: '/legacy',
        targetUrl: 'https://evil.example/current',
    ));
})->throws(InvalidArgumentException::class, 'Absolute redirect targets to evil.example are not allowed.');

it('rejects invalid or overlong regex redirect sources before saving', function (): void {
    config(['capell-url-manager.redirects.regex.max_pattern_length' => 8]);

    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/^([a-z]+)$/',
        targetUrl: '/target',
        matchType: RedirectMatchType::Regex,
    ));
})->throws(InvalidArgumentException::class, 'Regex redirect sources may not be longer than 8 characters.');

it('caches regex redirect candidates and invalidates them after rule writes', function (): void {
    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '#^/legacy/(.*)$#',
        targetUrl: '/current/$1',
        matchType: RedirectMatchType::Regex,
    ));

    $firstResolution = ResolveRedirectRuleAction::run('/legacy/first', recordHit: false);

    DB::table($redirectRule->getTable())
        ->where('id', $redirectRule->getKey())
        ->update(['target_url' => '/stale/$1']);

    $cachedResolution = ResolveRedirectRuleAction::run('/legacy/cached', recordHit: false);

    UpdateRedirectRuleAction::run($redirectRule, new RedirectRuleData(
        sourceUrl: '#^/legacy/(.*)$#',
        targetUrl: '/fresh/$1',
        matchType: RedirectMatchType::Regex,
    ));

    $freshResolution = ResolveRedirectRuleAction::run('/legacy/fresh', recordHit: false);

    expect($firstResolution?->targetUrl)->toBe('/current/first')
        ->and($cachedResolution?->targetUrl)->toBe('/current/cached')
        ->and($freshResolution?->targetUrl)->toBe('/fresh/fresh');
});

it('caches regex redirect candidates as serialization-stable arrays, never model objects', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '#^/legacy/(.*)$#',
        targetUrl: '/current/$1',
        matchType: RedirectMatchType::Regex,
    ));

    // Prime the regex-candidate cache.
    $primed = ResolveRedirectRuleAction::run('/legacy/first', recordHit: false);

    // Rebuild the regex-rules cache key and inspect the stored payload directly:
    // it must be a plain array of attribute arrays, not hydrated Eloquent models.
    // Caching model objects is what poisons the cache (__PHP_Incomplete_Class
    // once the autoload map shifts), reintroducing the 500-on-second-request bug.
    $version = Cache::get(InvalidateRedirectRuleRuntimeCacheAction::VERSION_KEY);
    $cacheKey = implode(':', [
        'capell-url-manager.redirects.regex-rules',
        'v2-array',
        is_string($version) ? $version : 'initial',
        'global',
        'global',
        'any',
    ]);
    $rawCached = Cache::get($cacheKey);

    expect($rawCached)->toBeArray()
        ->and($rawCached)->not->toBeEmpty();

    if (! is_array($rawCached)) {
        throw new UnexpectedValueException('Expected cached regex redirect rules to be an array.');
    }

    foreach ($rawCached as $row) {
        expect(is_object($row))->toBeFalse()
            ->and($row)->toBeArray();
    }

    // Second consecutive request served entirely from the cached array must still
    // resolve to a usable RedirectResolutionData (proving rehydration works, not
    // an Incomplete_Class read-back).
    $fromCache = ResolveRedirectRuleAction::run('/legacy/second', recordHit: false);

    expect($primed?->targetUrl)->toBe('/current/first')
        ->and($fromCache?->targetUrl)->toBe('/current/second')
        ->and($fromCache?->matchType)->toBe(RedirectMatchType::Regex);
});

it('rejects exact redirect loops before saving', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/a',
        targetUrl: '/b',
    ));

    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/b',
        targetUrl: '/a',
    ));
})->throws(InvalidArgumentException::class, 'This redirect would create a redirect loop or chain cycle.');

it('collapses exact redirect chains before saving', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/b',
        targetUrl: '/c',
    ));

    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/a',
        targetUrl: '/b',
    ));

    $resolution = ResolveRedirectRuleAction::run('/a', recordHit: false);

    expect($redirectRule->target_url)->toBe('/c')
        ->and($resolution?->targetUrl)->toBe('/c');
});

it('defers public hit writes until application termination by default', function (): void {
    config(['capell-url-manager.hit_recording.defer' => true]);

    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/deferred',
        targetUrl: '/target',
    ));

    ResolveRedirectRuleAction::run('/deferred');

    expect(RedirectHit::query()->count())->toBe(0)
        ->and($redirectRule->fresh()?->hit_count)->toBe(0);

    app()->terminate();

    expect(RedirectHit::query()->count())->toBe(1)
        ->and($redirectRule->fresh()?->hit_count)->toBe(1);
});

it('can queue public hit writes after application termination', function (): void {
    Queue::fake();
    config([
        'capell-url-manager.hit_recording.defer' => true,
        'capell-url-manager.hit_recording.queue' => true,
    ]);

    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/queued',
        targetUrl: '/target',
    ));

    ResolveRedirectRuleAction::run('/queued');
    app()->terminate();

    RecordRedirectHitAction::assertPushed(callback: static fn (RecordRedirectHitAction $action, array $parameters): bool => $parameters[0]->is($redirectRule) && $parameters[1] === '/queued');
    expect(RedirectHit::query()->count())->toBe(0);
});

it('records only the referring page of a redirect hit, never its query string or fragment', function (): void {
    config(['capell-url-manager.hit_recording.defer' => false]);
    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/tracked', targetUrl: '/target'));

    RecordRedirectHitAction::run($redirectRule, '/tracked', 'https://mail.example/inbox/42;jsessionid=ABC?token=secret#top');
    RecordRedirectHitAction::run($redirectRule, '/tracked', 'not a url');
    RecordRedirectHitAction::run($redirectRule, '/tracked');

    expect(RedirectHit::query()->orderBy('id')->pluck('referer_url')->all())
        ->toBe(['https://mail.example/inbox/42', null, null]);
});

it('keys the stored visitor hashes with the application key so they cannot be reversed from a leaked table', function (): void {
    config(['capell-url-manager.hit_recording.defer' => false]);
    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/tracked', targetUrl: '/target'));

    RecordRedirectHitAction::run($redirectRule, '/tracked', userAgent: 'Agent/1.0', ipAddress: '203.0.113.9');

    $hit = RedirectHit::query()->firstOrFail();

    $key = config('app.key');
    $key = is_string($key) ? $key : '';

    expect($hit->getAttribute('user_agent_hash'))->toBe(hash_hmac('sha256', 'Agent/1.0', $key))
        ->and($hit->getAttribute('ip_hash'))->toBe(hash_hmac('sha256', '203.0.113.9', $key))
        ->and($hit->getAttribute('ip_hash'))->not->toBe(hash('sha256', '203.0.113.9'));
});

it('prunes redirect hit rows older than the configured retention window', function (): void {
    config(['capell-url-manager.hit_recording.defer' => false]);

    $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/tracked',
        targetUrl: '/target',
    ));

    RecordRedirectHitAction::run($redirectRule, '/tracked');

    RedirectHit::query()->first()?->forceFill([
        'hit_at' => now()->subDays(400),
    ])->save();

    $deleted = PruneRedirectHitsAction::run(365);

    expect($deleted)->toBe(1)
        ->and(RedirectHit::query()->count())->toBe(0);
});

it('prunes stale not-found opportunities', function (): void {
    $stale = NotFoundOpportunity::query()->create([
        'source_url' => '/stale',
        'source_hash' => hash('sha256', '/stale'),
        'first_seen_at' => now()->subDays(181),
        'last_seen_at' => now()->subDays(181),
    ]);
    $recent = NotFoundOpportunity::query()->create([
        'source_url' => '/recent',
        'source_hash' => hash('sha256', '/recent'),
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    expect(PruneNotFoundOpportunitiesAction::run(180))->toBe(1)
        ->and(NotFoundOpportunity::query()->find($stale->getKey()))->toBeNull()
        ->and(NotFoundOpportunity::query()->find($recent->getKey()))->not->toBeNull();
});

it('keeps the deprecated canonical URL action working with its configurable policy', function (): void {
    config([
        'capell-url-manager.canonical.scheme' => 'https',
        'capell-url-manager.canonical.host' => 'www.example.test',
        'capell-url-manager.canonical.trailing_slash' => 'remove',
        'capell-url-manager.canonical.strip_query_keys' => ['utm_source', 'fbclid'],
    ]);

    $canonicalUrl = BuildCanonicalUrlAction::run('http://EXAMPLE.test/Docs/Install/?utm_source=newsletter&page=2&fbclid=abc');

    expect($canonicalUrl)->toBe('https://www.example.test/docs/install?page=2');
});

it('imports valid redirect rows and reports invalid rows', function (): void {
    $result = ImportRedirectRulesAction::run([
        [
            'source_url' => '/legacy',
            'target_url' => '/current',
            'status_code' => 302,
            'priority' => 25,
        ],
        [
            'source_url' => '/removed',
            'target_url' => '',
            'status_code' => 410,
        ],
        [
            'source_url' => '',
            'target_url' => '/missing-source',
        ],
    ]);

    $export = ExportRedirectRulesAction::run();

    expect($result->imported)->toBe(2)
        ->and($result->skipped)->toBe(1)
        ->and($result->errors)->toHaveCount(1)
        ->and($export)->toHaveCount(2)
        ->and($export[0]['source_url'])->toBe('/legacy')
        ->and($export[0]['status_code'])->toBe(302)
        ->and($export[0]['priority'])->toBe(25)
        ->and($export[1]['source_url'])->toBe('/removed')
        ->and($export[1]['target_url'])->toBe('')
        ->and($export[1]['status_code'])->toBe(410);
});

it('parses malformed redirect csv rows and imports only safe valid rows', function (): void {
    $csv = implode("\n", [
        'source_url,target_url,status_code,match_type,,notes',
        '/legacy,/current,301,exact,ignored,Valid row',
        '/missing-target,,301,exact,ignored,Missing target',
        '/bad-match,/target,301,not-a-match-type,ignored,Bad match type',
        ',/missing-source,301,exact,ignored,Missing source',
    ]);

    $rows = ParseRedirectRulesCsvAction::run($csv);
    $preview = PreviewRedirectRulesImportAction::run($rows);
    $import = ImportRedirectRulesAction::run($rows);

    expect($rows)->toHaveCount(4)
        ->and($rows[0])->toBe([
            'source_url' => '/legacy',
            'target_url' => '/current',
            'status_code' => '301',
            'match_type' => 'exact',
            'notes' => 'Valid row',
        ])
        ->and($preview->imported)->toBe(1)
        ->and($preview->skipped)->toBe(3)
        ->and($preview->errors)->toHaveCount(3)
        ->and($import->imported)->toBe(1)
        ->and($import->skipped)->toBe(3)
        ->and(RedirectRule::query()->pluck('source_url')->all())->toBe(['/legacy']);
});

it('previews redirect imports with the same safety policy as import', function (): void {
    config([
        'app.url' => 'https://capell.test',
        'capell-url-manager.redirects.absolute_target_allowed_hosts' => [],
    ]);

    $result = PreviewRedirectRulesImportAction::run([
        [
            'source_url' => '/legacy',
            'target_url' => 'https://evil.example/current',
        ],
    ]);

    expect($result->imported)->toBe(0)
        ->and($result->skipped)->toBe(1)
        ->and($result->errors[0])->toContain('Absolute redirect targets to evil.example are not allowed.');
});

it('records redirects for changed page urls', function (): void {
    $redirectRule = RecordChangedUrlRedirectAction::run(new ChangedUrlRedirectData(
        previousUrl: '/old-page/',
        currentUrl: '/new-page/',
        siteId: 10,
        languageId: 20,
        notes: 'Recorded from a page URL change.',
        createdByUserId: 30,
    ));

    $resolution = ResolveRedirectRuleAction::run('/old-page', siteId: 10, languageId: 20, recordHit: false);

    expect($redirectRule)->toBeInstanceOf(RedirectRule::class)
        ->and($redirectRule?->source_url)->toBe('/old-page')
        ->and($redirectRule?->target_url)->toBe('/new-page')
        ->and($redirectRule?->notes)->toBe('Recorded from a page URL change.')
        ->and($redirectRule?->created_by_user_id)->toBe(30)
        ->and($resolution?->targetUrl)->toBe('/new-page');
});

it('records no redirect when a changed url has no previous address', function (string $previousUrl): void {
    $redirectRule = RecordChangedUrlRedirectAction::run(new ChangedUrlRedirectData(
        previousUrl: $previousUrl,
        currentUrl: '/new-page',
        siteId: 10,
        languageId: 20,
    ));

    expect($redirectRule)->toBeNull()
        ->and(RedirectRule::query()->count())->toBe(0);
})->with(['empty' => [''], 'whitespace' => ['   ']]);

it('records prefix redirects when a parent page url changes', function (): void {
    RecordChangedUrlRedirectAction::run(new ChangedUrlRedirectData(
        previousUrl: '/services',
        currentUrl: '/what-we-do',
        siteId: 10,
        languageId: 20,
    ));

    $resolution = ResolveRedirectRuleAction::run('/services/design', siteId: 10, languageId: 20, recordHit: false);

    expect($resolution?->targetUrl)->toBe('/what-we-do/design')
        ->and($resolution?->matchType)->toBe(RedirectMatchType::Prefix);
});

it('does not record a redirect when changed page urls normalize to the same path', function (): void {
    $redirectRule = RecordChangedUrlRedirectAction::run(new ChangedUrlRedirectData(
        previousUrl: '/same-page/',
        currentUrl: '/same-page',
    ));

    expect($redirectRule)->toBeNull()
        ->and(RedirectRule::query()->count())->toBe(0);
});

it('refuses to replace an existing redirect when asked only to create one', function (): void {
    $existing = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/taken', targetUrl: '/first'));

    expect(fn () => UpsertRedirectRuleAction::run(
        new RedirectRuleData(sourceUrl: '/taken/', targetUrl: '/second'),
        replaceExisting: false,
    ))->toThrow(ValidationException::class);

    // One that already leads there is no conflict: it is used as it is.
    $same = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/taken', targetUrl: '/first', notes: 'Imported again'), replaceExisting: false);

    expect($same->getKey())->toBe($existing->getKey())
        ->and($existing->refresh()->target_url)->toBe('/first')
        ->and($existing->notes)->not->toBe('Imported again')
        ->and(RedirectRule::query()->count())->toBe(1);

    $replaced = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/taken', targetUrl: '/second'));

    expect($replaced->getKey())->toBe($existing->getKey())
        ->and($replaced->target_url)->toBe('/second');
});

it('lets a page move back to a url it used to occupy without a redirect loop', function (): void {
    RecordChangedUrlRedirectAction::run(new ChangedUrlRedirectData(previousUrl: '/about', currentUrl: '/about-us', siteId: 10, languageId: 20));

    $reverse = RecordChangedUrlRedirectAction::run(new ChangedUrlRedirectData(previousUrl: '/about-us', currentUrl: '/about', siteId: 10, languageId: 20));

    $movedAway = ResolveRedirectRuleAction::run('/about-us', siteId: 10, languageId: 20);

    expect($reverse?->source_url)->toBe('/about-us')
        ->and($reverse?->target_url)->toBe('/about')
        ->and(ResolveRedirectRuleAction::run('/about', siteId: 10, languageId: 20))->toBeNull()
        ->and($movedAway)->not->toBeNull()
        ->and($movedAway?->targetUrl)->toBe('/about')
        ->and(RedirectRule::query()->where('source_url', '/about')->where('status', 'active')->count())->toBe(0);
});

it('refuses to activate a redirect that would close a loop with rules activated since it was saved', function (): void {
    $dormant = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/a', targetUrl: '/b', status: RedirectRuleStatus::Inactive));
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/b', targetUrl: '/a'));

    expect(fn (): int => SetRedirectRuleStatusAction::run($dormant, RedirectRuleStatus::Active))
        ->toThrow(InvalidArgumentException::class)
        ->and($dormant->refresh()->status)->toBe(RedirectRuleStatus::Inactive);
});

it('leaves every rule inactive when one rule in a bulk activation would loop', function (): void {
    $fine = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/fine', targetUrl: '/elsewhere', status: RedirectRuleStatus::Inactive));
    $looping = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/x', targetUrl: '/y', status: RedirectRuleStatus::Inactive));
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/y', targetUrl: '/x'));

    expect(fn (): int => SetRedirectRuleStatusAction::run(collect([$fine, $looping]), RedirectRuleStatus::Active))
        ->toThrow(InvalidArgumentException::class)
        ->and($fine->refresh()->status)->toBe(RedirectRuleStatus::Inactive);
});

it('flattens the chain a rule joins when it is activated', function (): void {
    $dormant = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/old', targetUrl: '/mid', status: RedirectRuleStatus::Inactive));
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/mid', targetUrl: '/final'));

    SetRedirectRuleStatusAction::run($dormant, RedirectRuleStatus::Active);

    expect($dormant->refresh()->target_url)->toBe('/final');
});

it('refuses a prefix redirect whose target sits inside its own prefix', function (): void {
    expect(fn () => UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/docs', targetUrl: '/docs/v2', matchType: RedirectMatchType::Prefix)))
        ->toThrow(InvalidArgumentException::class);

    $sibling = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/docs', targetUrl: '/docs-v2', matchType: RedirectMatchType::Prefix));

    expect($sibling->exists)->toBeTrue();
});

it('reports the active regex rules a request never reaches because of the checked-rules limit', function (): void {
    config(['capell-url-manager.redirects.regex.max_rules_checked' => 2]);

    foreach (['/a', '/b', '/c'] as $path) {
        UpsertRedirectRuleAction::run(new RedirectRuleData(
            sourceUrl: '#^' . $path . '/(.*)$#',
            targetUrl: '/target/$1',
            matchType: RedirectMatchType::Regex,
            siteId: 1,
            languageId: 1,
        ));
    }

    $action = CountRedirectRegexRulesBeyondLimitAction::make();

    expect($action->handle(1, 1))->toBe(1)
        ->and($action->handle(2, 1))->toBe(0)
        ->and($action->scopesOverLimit())->toBe([['site_id' => 1, 'language_id' => 1, 'count' => 3]])
        ->and((new UrlManagerHealthCheck)->regexRuleLimitCheck()->passed)->toBeFalse();
});
