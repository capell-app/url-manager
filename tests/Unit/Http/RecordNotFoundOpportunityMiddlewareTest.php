<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Symfony\Component\HttpFoundation\Response;

it('records frontend 404 responses as not-found opportunities', function (): void {
    config([
        'capell-url-manager.not_found.capture_middleware_enabled' => true,
        'capell-url-manager.not_found.ignored_path_prefixes' => ['/admin'],
    ]);

    $request = Request::create('/missing-page?utm_source=test');
    $request->attributes->set('site', tap(new Site, fn (Site $site): Site => $site->forceFill(['id' => 1])));
    $request->attributes->set('language', tap(new Language, fn (Language $language): Language => $language->forceFill(['id' => 2])));

    $response = (new RecordNotFoundOpportunityMiddleware)->handle(
        $request,
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    $opportunity = NotFoundOpportunity::query()->first();

    expect($response->getStatusCode())->toBe(404)
        ->and($opportunity?->source_url)->toBe('/missing-page')
        ->and($opportunity?->site_id)->toBe(1)
        ->and($opportunity?->language_id)->toBe(2)
        ->and($opportunity?->context['source'] ?? null)->toBe('frontend_404_middleware');
});

it('stores the referring page without its query string and keeps no raw header', function (): void {
    config([
        'capell-url-manager.not_found.capture_middleware_enabled' => true,
        'capell-url-manager.not_found.ignored_path_prefixes' => [],
    ]);

    $request = Request::create('/missing-page', server: ['HTTP_REFERER' => 'https://partner.example/links?session=abc123#top']);

    (new RecordNotFoundOpportunityMiddleware)->handle(
        $request,
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    $opportunity = NotFoundOpportunity::query()->firstOrFail();

    expect($opportunity->last_referrer_url)->toBe('https://partner.example/links')
        ->and($opportunity->context)->toBe(['source' => 'frontend_404_middleware'])
        ->and(json_encode($opportunity->getAttributes()))->not->toContain('abc123');
});

it('keeps a self-referral, because a broken link on the site itself is the most useful referrer', function (): void {
    config(['capell-url-manager.not_found.capture_middleware_enabled' => true, 'capell-url-manager.not_found.ignored_path_prefixes' => []]);

    (new RecordNotFoundOpportunityMiddleware)->handle(
        Request::create('http://shop.test/missing', server: ['HTTP_REFERER' => 'http://shop.test/about?ref=nav']),
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    expect(NotFoundOpportunity::query()->firstOrFail()->last_referrer_url)->toBe('http://shop.test/about');
});

it('records the 404 without a referrer when the Referer header is junk or overlong', function (string $header): void {
    config(['capell-url-manager.not_found.capture_middleware_enabled' => true, 'capell-url-manager.not_found.ignored_path_prefixes' => []]);

    $response = (new RecordNotFoundOpportunityMiddleware)->handle(
        Request::create('/missing-page', server: ['HTTP_REFERER' => $header]),
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    expect($response->getStatusCode())->toBe(404)
        ->and(NotFoundOpportunity::query()->firstOrFail()->last_referrer_url)->toBeNull();
})->with([
    'overlong' => fn (): string => 'https://partner.example/' . str_repeat('a', 2100),
    'invalid utf-8' => "https://partner.example/caf\xE9",
    'markup host' => 'https://<b>.example/',
    'not a url' => 'about:blank',
]);

it('returns the 404 unchanged and reports the failure when recording cannot be persisted', function (): void {
    config(['capell-url-manager.not_found.capture_middleware_enabled' => true, 'capell-url-manager.not_found.ignored_path_prefixes' => []]);
    Exceptions::fake();
    NotFoundOpportunity::saving(static function (): never {
        throw new RuntimeException('database is read-only');
    });

    try {
        $response = (new RecordNotFoundOpportunityMiddleware)->handle(
            Request::create('/missing-page'),
            static fn (): Response => new Response('Not found', Response::HTTP_NOT_FOUND),
        );
    } finally {
        NotFoundOpportunity::flushEventListeners();
    }

    expect($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('Not found');
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'database is read-only');
});

it('does not record ignored 404 paths', function (): void {
    config([
        'capell-url-manager.not_found.capture_middleware_enabled' => true,
        'capell-url-manager.not_found.ignored_path_prefixes' => ['/admin'],
    ]);

    (new RecordNotFoundOpportunityMiddleware)->handle(
        Request::create('/admin/missing'),
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    expect(NotFoundOpportunity::query()->count())->toBe(0);
});

it('serves managed 410 gone rules before the frontend 404 response is recorded', function (): void {
    config(['capell-url-manager.hit_recording.defer' => false]);

    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/retired-page',
        targetUrl: '',
        siteId: 1,
        languageId: 2,
        statusCode: Response::HTTP_GONE,
    ));

    $request = Request::create('/retired-page?utm_source=test');
    $response = (new RecordNotFoundOpportunityMiddleware)->handle(
        $request,
        static fn (Request $request): Response => (new ServeGoneRedirectRuleMiddleware)->handle(
            $request,
            static function (Request $request): Response {
                $request->attributes->set('site', tap(new Site, fn (Site $site): Site => $site->forceFill(['id' => 1])));
                $request->attributes->set('language', tap(new Language, fn (Language $language): Language => $language->forceFill(['id' => 2])));

                return new Response('', Response::HTTP_NOT_FOUND);
            },
        ),
    );

    expect($response->getStatusCode())->toBe(Response::HTTP_GONE)
        ->and((string) $response->getContent())->toContain(__('capell-url-manager::generic.gone_page_title'))
        ->and(NotFoundOpportunity::query()->count())->toBe(0);
});

it('preserves successful and redirect responses even when a matching gone rule exists', function (int $statusCode): void {
    config(['capell-url-manager.hit_recording.defer' => false]);

    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/retired-page',
        targetUrl: '',
        statusCode: Response::HTTP_GONE,
    ));

    $response = (new ServeGoneRedirectRuleMiddleware)->handle(
        Request::create('/retired-page'),
        static fn (): Response => new Response('', $statusCode),
    );

    expect($response->getStatusCode())->toBe($statusCode);
})->with([
    'successful response' => Response::HTTP_OK,
    'redirect response' => Response::HTTP_MOVED_PERMANENTLY,
]);
