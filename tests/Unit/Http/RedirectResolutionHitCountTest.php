<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\UrlManager\Actions\ScheduleRedirectHitAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Models\RedirectHit;
use Capell\UrlManager\Support\Redirects\UrlManagerRedirectResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

it('records a Gone visit once when Core resolution falls through to the recovery middleware', function (): void {
    $rule = UpsertRedirectRuleAction::run(new RedirectRuleData('/count-gone-once', '', siteId: 1, languageId: 1, statusCode: 410));
    $site = Site::query()->findOrFail(1);
    $language = Language::query()->findOrFail(1);
    $request = Request::create('/count-gone-once');
    $request->attributes->set('site', $site);
    $request->attributes->set('language', $language);

    app()->instance('request', $request);

    expect((new UrlManagerRedirectResolver)->resolve($site, $language, '/count-gone-once'))->toBeNull();
    $response = (new ServeGoneRedirectRuleMiddleware)->handle($request, static fn (Request $request): Response => new Response('', Response::HTTP_NOT_FOUND));
    expect($rule->fresh()?->hit_count)->toBe(0);
    app()->terminate();

    expect($response->getStatusCode())->toBe(410)
        ->and($rule->fresh()?->hit_count)->toBe(1)
        ->and(RedirectHit::query()->where('redirect_rule_id', $rule->getKey())->count())->toBe(1);
});

it('defers the resolved-rule lookup as well as its hit write until termination', function (): void {
    $rule = UpsertRedirectRuleAction::run(new RedirectRuleData('/deferred-hit-lookup', '/destination'));
    config(['capell-url-manager.hit_recording.defer' => true, 'capell-url-manager.hit_recording.queue' => false]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        ScheduleRedirectHitAction::run($rule->id, '/deferred-hit-lookup');
        expect(DB::getQueryLog())->toBeEmpty();
        app()->terminate();
        expect($rule->fresh()?->hit_count)->toBe(1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('still records a successful redirect through the Core resolver exactly once', function (): void {
    $rule = UpsertRedirectRuleAction::run(new RedirectRuleData('/count-move-once', '/destination', siteId: 1, languageId: 1));
    $decision = (new UrlManagerRedirectResolver)->resolve(Site::query()->findOrFail(1), Language::query()->findOrFail(1), '/count-move-once');
    expect($rule->fresh()?->hit_count)->toBe(0);
    app()->terminate();
    expect($decision?->statusCode)->toBe(301)
        ->and($decision?->targetUrl)->toBe('/destination')
        ->and($rule->fresh()?->hit_count)->toBe(1)
        ->and(RedirectHit::query()->where('redirect_rule_id', $rule->getKey())->count())->toBe(1);
});
