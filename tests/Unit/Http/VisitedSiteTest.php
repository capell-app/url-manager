<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\State\FrontendState;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Http\Middleware\ServeGoneRedirectRuleMiddleware;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    config([
        'capell-url-manager.not_found.capture_middleware_enabled' => true,
        'capell-url-manager.not_found.ignored_path_prefixes' => [],
    ]);

    // Capell's public pages note the site here while they look for the page, and nowhere on the request.
    $visit = new FrontendState;
    app()->instance(FrontendState::class, $visit);
    $this->lookForPage = static function () use ($visit): Response {
        $visit->withSite(Site::query()->findOrFail(1))
            ->withLanguage(Language::query()->findOrFail(1))
            ->withRelativePath('/old-page');

        return new Response('', Response::HTTP_NOT_FOUND);
    };
});

it('lists a broken link for the site and the language that were visited', function (): void {
    (new RecordNotFoundOpportunityMiddleware)->handle(Request::create('https://shop.test/de/old-page'), $this->lookForPage);

    $opportunity = NotFoundOpportunity::query()->sole();

    expect($opportunity->site_id)->toBe(1)
        ->and($opportunity->language_id)->toBe(1)
        // As a redirect is looked up: without the part that belongs to the address of the site.
        ->and($opportunity->source_url)->toBe('/old-page');
});

it('answers as gone where the address was marked as gone for one site', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData('/old-page', '', siteId: 1, languageId: 1, statusCode: 410));

    $response = (new ServeGoneRedirectRuleMiddleware)->handle(Request::create('https://shop.test/de/old-page'), $this->lookForPage);

    expect($response->getStatusCode())->toBe(410);
});

it('keeps an address that belongs to no site as it was asked for', function (): void {
    (new RecordNotFoundOpportunityMiddleware)->handle(
        Request::create('https://shop.test/de/old-page'),
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    $opportunity = NotFoundOpportunity::query()->sole();

    expect($opportunity->site_id)->toBeNull()
        ->and($opportunity->source_url)->toBe('/de/old-page');
});
