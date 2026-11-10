<?php

declare(strict_types=1);

use Capell\Core\Support\Permissions\SiteAccess;
use Capell\UrlManager\Actions\ConvertNotFoundOpportunityToRedirectAction;
use Capell\UrlManager\Actions\ImportSeoSuiteBrokenLinksAction;
use Capell\UrlManager\Actions\PruneNotFoundOpportunitiesAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Data\ConvertNotFoundOpportunityData;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Exceptions\NotFoundOpportunityCapacityReachedException;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 2) . '/Helpers.php';

/**
 * Runs $concurrentWrite once, straight after the first query that touches the 404
 * table, standing in for a second request that lands between this request's read
 * and its write.
 */
function urlManagerInterleaveConcurrentWrite(Closure $concurrentWrite): void
{
    $fired = false;

    DB::listen(static function (QueryExecuted $query) use (&$fired, $concurrentWrite): void {
        if ($fired || ! str_contains($query->sql, 'url_manager_not_found_opportunities')) {
            return;
        }

        $fired = true;
        $concurrentWrite();
    });
}

function urlManagerMiss(string $path, string $ip = '203.0.113.10'): Response
{
    $request = Request::create($path, server: ['REMOTE_ADDR' => $ip]);

    return (new RecordNotFoundOpportunityMiddleware)->handle(
        $request,
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );
}

beforeEach(function (): void {
    RateLimiter::clear('capell-url-manager:not-found-client:' . hash('sha256', '203.0.113.10'));
    RateLimiter::clear('capell-url-manager:not-found-client:' . hash('sha256', '198.51.100.7'));
});

it('keeps a hit that a concurrent request counted between this request reading and writing the row', function (): void {
    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/busy-missing-page'));

    urlManagerInterleaveConcurrentWrite(static function (): void {
        DB::table('url_manager_not_found_opportunities')
            ->where('source_hash', hash('sha256', '/busy-missing-page'))
            ->increment('hit_count');
    });

    $opportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/busy-missing-page'));

    expect($opportunity->refresh()->hit_count)->toBe(3)
        ->and(NotFoundOpportunity::query()->count())->toBe(1);
});

it('counts a concurrent first miss on an unscoped URL once instead of inserting a duplicate row', function (): void {
    // The unique index cannot stop this: NULL site and language never collide.
    urlManagerInterleaveConcurrentWrite(static function (): void {
        DB::table('url_manager_not_found_opportunities')->insert([
            'site_id' => null,
            'language_id' => null,
            'source_url' => '/first-miss',
            'source_hash' => hash('sha256', '/first-miss'),
            'hit_count' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $opportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/first-miss'));

    expect(NotFoundOpportunity::query()->where('source_hash', hash('sha256', '/first-miss'))->count())->toBe(1)
        ->and($opportunity->refresh()->hit_count)->toBe(2);
});

it('keeps a suggestion the suggestion builder found when the URL is missed again', function (): void {
    $opportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/old-guide'));
    $opportunity->forceFill(['suggested_target_url' => '/guides/current'])->save();

    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/old-guide'));

    expect($opportunity->refresh()->suggested_target_url)->toBe('/guides/current')
        ->and($opportunity->hit_count)->toBe(2);
});

it('stops recording new URLs once the tracked URL limit is reached while existing URLs keep counting', function (): void {
    config(['capell-url-manager.not_found.max_tracked_urls' => 2]);

    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/one'));
    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/two'));

    expect(fn (): NotFoundOpportunity => RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/three')))
        ->toThrow(NotFoundOpportunityCapacityReachedException::class);

    $existing = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/one'));

    expect(NotFoundOpportunity::query()->count())->toBe(2)
        ->and($existing->hit_count)->toBe(2);
});

it('returns the visitor 404 without reporting an error when the table is full', function (): void {
    Exceptions::fake();
    config([
        'capell-url-manager.not_found.max_tracked_urls' => 1,
        'capell-url-manager.not_found.ignored_path_prefixes' => [],
    ]);

    urlManagerMiss('/first');
    $response = urlManagerMiss('/second');

    expect($response->getStatusCode())->toBe(404)
        ->and(NotFoundOpportunity::query()->pluck('source_url')->all())->toBe(['/first']);

    Exceptions::assertNothingReported();
});

it('stops recording misses from one client address that walks many URLs, without affecting other clients', function (): void {
    config([
        'capell-url-manager.not_found.max_recordings_per_client_per_minute' => 5,
        'capell-url-manager.not_found.ignored_path_prefixes' => [],
    ]);

    foreach (range(1, 40) as $probe) {
        expect(urlManagerMiss('/wp-admin/probe-' . $probe)->getStatusCode())->toBe(404);
    }

    urlManagerMiss('/real-broken-link', '198.51.100.7');

    expect(NotFoundOpportunity::query()->where('source_url', 'like', '/wp-admin/probe-%')->count())->toBe(5)
        ->and(NotFoundOpportunity::query()->where('source_url', '/real-broken-link')->exists())->toBeTrue()
        ->and(json_encode(NotFoundOpportunity::query()->get()->toArray()))->not->toContain('203.0.113.10');
});

it('imports only broken links that point at this site, scopes them to the linking page site and never inflates hits', function (): void {
    config(['app.url' => 'https://www.capell.test']);
    Schema::dropIfExists('broken_links');
    Schema::create('broken_links', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('page_id')->nullable();
        $table->string('target_url');
        $table->integer('http_status')->nullable();
        $table->timestamps();
    });
    Schema::withoutForeignKeyConstraints(static function (): void {
        DB::table('pages')->insert([
            'id' => 501,
            'name' => 'Linking page',
            'blueprint_id' => 1,
            'layout_id' => 1,
            'site_id' => 10,
            '_lft' => 1,
            '_rgt' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });
    DB::table('broken_links')->insert([
        ['page_id' => 501, 'target_url' => 'https://www.capell.test/retired-guide', 'http_status' => 404, 'created_at' => now(), 'updated_at' => now()],
        ['page_id' => 501, 'target_url' => '/relative-missing', 'http_status' => 410, 'created_at' => now(), 'updated_at' => now()],
        ['page_id' => 501, 'target_url' => 'https://other-company.example/missing', 'http_status' => 404, 'created_at' => now(), 'updated_at' => now()],
        ['page_id' => 501, 'target_url' => '//evil.example/scheme-relative', 'http_status' => 404, 'created_at' => now(), 'updated_at' => now()],
        ['page_id' => 501, 'target_url' => 'javascript:alert(1)', 'http_status' => 404, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $access = SiteAccess::forActor(urlManagerActor());

    $firstRun = ImportSeoSuiteBrokenLinksAction::run($access);
    $secondRun = ImportSeoSuiteBrokenLinksAction::run($access);

    $opportunities = NotFoundOpportunity::query()->orderBy('source_url')->get();

    expect([$firstRun->created, $firstRun->alreadyTracked])->toBe([2, 0])
        ->and([$secondRun->created, $secondRun->alreadyTracked])->toBe([0, 2])
        ->and($opportunities->pluck('source_url')->all())->toBe(['/relative-missing', '/retired-guide'])
        ->and($opportunities->pluck('site_id')->unique()->all())->toBe([10])
        ->and($opportunities->pluck('hit_count')->unique()->all())->toBe([0]);
});

it('returns the normal 404 when the cache behind the rate limiter is down', function (): void {
    Exceptions::fake();
    config(['capell-url-manager.not_found.ignored_path_prefixes' => []]);
    RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('Cache store unreachable.'));

    $response = urlManagerMiss('/missing-while-cache-down');

    expect($response->getStatusCode())->toBe(404)
        ->and(NotFoundOpportunity::query()->count())->toBe(0);

    Exceptions::assertReported(RuntimeException::class);
});

it('refuses a new URL when another request takes the last slot between this request missing and admitting it', function (): void {
    config(['capell-url-manager.not_found.max_tracked_urls' => 2]);
    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/already-tracked'));

    urlManagerInterleaveConcurrentWrite(static function (): void {
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/took-the-last-slot'));
    });

    expect(fn (): NotFoundOpportunity => RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/this-new-url')))
        ->toThrow(NotFoundOpportunityCapacityReachedException::class);

    expect(NotFoundOpportunity::query()->pluck('source_url')->sort()->values()->all())->toBe(['/already-tracked', '/took-the-last-slot'])
        ->and(DB::table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->value('tracked'))->toBe(2);
});

it('lets the database refuse a second row for the same site-less URL', function (): void {
    $row = static fn (): array => [
        'site_id' => null,
        'language_id' => null,
        'source_url' => '/duplicate',
        'source_hash' => hash('sha256', '/duplicate'),
        'hit_count' => 1,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
        'status' => 'open',
        'created_at' => now(),
        'updated_at' => now(),
    ];

    DB::table('url_manager_not_found_opportunities')->insert($row());

    expect(fn (): bool => DB::table('url_manager_not_found_opportunities')->insert($row()))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('records nothing and still returns the visitor 404 when the database fails while admitting a new URL', function (): void {
    Exceptions::fake();
    config(['capell-url-manager.not_found.ignored_path_prefixes' => []]);
    $trackedBefore = DB::table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->value('tracked');

    DB::listen(static function (QueryExecuted $query): void {
        if (str_starts_with(strtolower($query->sql), 'insert into "url_manager_not_found_opportunities"')) {
            throw new RuntimeException('Database went away mid-admission.');
        }
    });

    $response = urlManagerMiss('/missing-while-database-fails');

    expect($response->getStatusCode())->toBe(404)
        ->and(NotFoundOpportunity::query()->count())->toBe(0)
        ->and(DB::table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->value('tracked'))->toBe($trackedBefore);

    Exceptions::assertReported(RuntimeException::class);
});

it('frees capacity when old opportunities are pruned', function (): void {
    config(['capell-url-manager.not_found.max_tracked_urls' => 1]);
    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/stale'))
        ->forceFill(['last_seen_at' => now()->subDays(400)])
        ->save();

    expect(fn (): NotFoundOpportunity => RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/fresh')))
        ->toThrow(NotFoundOpportunityCapacityReachedException::class);

    expect(PruneNotFoundOpportunitiesAction::run(180))->toBe(1);

    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/fresh'));

    expect(NotFoundOpportunity::query()->pluck('source_url')->all())->toBe(['/fresh']);
});

it('converts an opportunity on an assigned site for a site-scoped editor', function (): void {
    $own = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/own-miss', siteId: 10));
    $foreign = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/foreign-miss', siteId: 1));
    $installWide = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/install-wide-miss'));
    $access = SiteAccess::forActor(urlManagerActor([10]));

    foreach ([$foreign, $installWide] as $refused) {
        expect(fn (): RedirectRule => ConvertNotFoundOpportunityToRedirectAction::run(new ConvertNotFoundOpportunityData(urlManagerKey($refused), '/elsewhere'), $access))
            ->toThrow(AuthorizationException::class);
    }

    $rule = ConvertNotFoundOpportunityToRedirectAction::run(new ConvertNotFoundOpportunityData(urlManagerKey($own), '/own-current'), $access);

    expect($rule->site_id)->toBe(10)
        ->and(RedirectRule::query()->pluck('source_url')->all())->toBe(['/own-miss'])
        ->and($own->refresh()->status->value)->toBe('converted');
});
