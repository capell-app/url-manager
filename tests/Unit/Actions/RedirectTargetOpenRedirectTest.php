<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectTargetHostGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Persist a rule directly, bypassing save-time validation, as a legacy or
 * imported row would be.
 */
function storeOpenRedirectRule(RedirectMatchType $matchType, string $sourceUrl, string $targetUrl, int $statusCode = 301): RedirectRule
{
    $redirectRule = new RedirectRule;
    $redirectRule->setAttribute('source_url', $sourceUrl);
    $redirectRule->setAttribute('source_hash', hash('sha256', $sourceUrl));
    $redirectRule->setAttribute('target_url', $targetUrl);
    $redirectRule->setAttribute('target_hash', hash('sha256', $targetUrl));
    $redirectRule->setAttribute('status_code', $statusCode);
    $redirectRule->setAttribute('match_type', $matchType);
    $redirectRule->setAttribute('status', RedirectRuleStatus::Active);
    $redirectRule->setAttribute('priority', 0);
    $redirectRule->setAttribute('preserve_query', false);
    $redirectRule->save();

    return $redirectRule;
}

beforeEach(function (): void {
    config([
        'app.url' => 'https://app.test',
        'capell-url-manager.redirects.absolute_target_allowed_hosts' => [],
        'capell-url-manager.redirects.allow_app_url_host' => true,
    ]);
});

it('never lets a prefix join form a scheme-relative target', function (string $targetUrl, string $requestUrl, string $expectedTarget): void {
    storeOpenRedirectRule(RedirectMatchType::Prefix, '/old', $targetUrl);

    $resolution = ResolveRedirectRuleAction::run($requestUrl, recordHit: false);

    expect($resolution?->targetUrl)->toBe($expectedTarget);
})->with([
    'root target, doubled remainder' => ['/', '/old//evil.com', '/evil.com'],
    'root target, tripled remainder' => ['/', '/old///evil.com', '/evil.com'],
    'trailing slash target' => ['/new/', '/old/page', '/new/page'],
    'plain join' => ['/new', '/old/page', '/new/page'],
    'exact prefix' => ['/new', '/old', '/new'],
]);

it('refuses unsafe stored redirect targets', function (string $targetUrl): void {
    storeOpenRedirectRule(RedirectMatchType::Exact, '/go', $targetUrl);

    expect(ResolveRedirectRuleAction::run('/go', recordHit: false))->toBeNull();
})->with([
    'backslash after slash' => ['/\\evil.com'],
    'leading backslashes' => ['\\\\evil.com'],
    'protocol relative' => ['//evil.com'],
    'triple slash' => ['///evil.com'],
    'tab in authority' => ["/\t/evil.com"],
    'javascript scheme' => ['javascript:alert(1)'],
    'credentials in authority' => ['https://app.test@evil.com/'],
    'off-allowlist host' => ['https://evil.com/'],
    'encoded leading slashes' => ['/%2F%2Fevil.com'],
    'encoded leading backslash' => ['/%5Cevil.com'],
    'encoded control before slash' => ['/%09%2Fevil.com'],
]);

it('rejects encoded leading authority shapes when saving', function (string $target): void {
    expect(fn () => UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/encoded-source', targetUrl: $target)))
        ->toThrow(InvalidArgumentException::class);
    expect(RedirectRule::query()->where('source_url', '/encoded-source')->exists())->toBeFalse();
})->with(['/%2F%2Fevil.com', '/%5Cevil.com', '/%09%2Fevil.com']);

it('keeps ordinary encoded local paths and encoded query values valid', function (string $target): void {
    expect(RedirectTargetHostGuard::isAllowedTargetUrl($target))->toBeTrue();
})->with(['/docs%2Fguide', '/files/%E2%9C%93', '/local?next=%2F%2Fevil.com', '/local/%255Cname']);

it('saves and resolves ordinary encoded local paths', function (string $target): void {
    $rule = UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/encoded-local', targetUrl: $target));
    $resolution = ResolveRedirectRuleAction::run('/encoded-local', recordHit: false);
    assert($resolution !== null);

    expect($rule->target_url)->toBe(strtolower($target))
        ->and($resolution->targetUrl)->toBe(strtolower($target));
})->with(['/docs%2Fguide', '/files/%E2%9C%93']);

it('refuses a regex substitution that produces a backslash target', function (): void {
    storeOpenRedirectRule(RedirectMatchType::Regex, '#^/r/(.+)$#', '/$1');

    expect(ResolveRedirectRuleAction::run('/r/\\evil.com', recordHit: false))->toBeNull();
});

it('refuses a regex substitution that produces an encoded authority prefix', function (): void {
    storeOpenRedirectRule(RedirectMatchType::Regex, '#^/r/(.+)$#', '/$1');

    expect(ResolveRedirectRuleAction::run('/r/%2Fevil.com', recordHit: false))->toBeNull();
});

it('allows absolute targets on a domain the install serves', function (): void {
    $site = Site::withoutEvents(fn (): Site => Site::factory()->create());
    SiteDomain::withoutEvents(fn (): SiteDomain => SiteDomain::factory()->for($site)->create(['domain' => 'served.example']));

    storeOpenRedirectRule(RedirectMatchType::Exact, '/moved', 'https://served.example/new');

    $resolution = ResolveRedirectRuleAction::run('/moved', recordHit: false);

    expect($resolution?->targetUrl)->toBe('https://served.example/new')
        ->and(RedirectTargetHostGuard::isAllowedTargetUrl('https://app.test/x'))->toBeTrue()
        ->and(RedirectTargetHostGuard::isAllowedTargetUrl('/local/path?q=1'))->toBeTrue();
});

it('answers a pathless request URI on a 404 with the 404, not a server error', function (): void {
    $request = Request::create('/placeholder');
    $request->server->set('REQUEST_URI', '//host');

    $response = (new ServeGoneRedirectRuleMiddleware)->handle(
        $request,
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    expect($response->getStatusCode())->toBe(Response::HTTP_NOT_FOUND);
});
