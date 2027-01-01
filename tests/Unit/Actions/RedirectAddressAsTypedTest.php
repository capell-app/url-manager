<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\UrlManager\Actions\BuildRedirectImportPlanAction;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectImportSourceData;
use Capell\UrlManager\Data\RedirectResolutionData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Support\Redirects\UrlManagerRedirectResolver;
use Illuminate\Http\Request;

function redirectGoesTo(string $address): ?string
{
    $resolution = ResolveRedirectRuleAction::run($address, recordHit: false);

    return $resolution instanceof RedirectResolutionData ? $resolution->targetUrl : null;
}

it('sends visitors to the target as it was typed', function (string $target): void {
    config(['app.url' => 'https://app.test']);
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/old', targetUrl: $target));

    expect(redirectGoesTo('/old'))->toBe($target);
})->with([
    'a file with capitals' => '/storage/12/Price-List.pdf',
    'a file with capitals on the address of the site' => 'https://app.test/storage/12/Price-List.pdf',
    'a page with a query' => '/contact?topic=Offer',
    'a place on a page' => '/about#Team',
]);

it('keeps the query of the visitor before the place on the page', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/old', targetUrl: '/about#team'));
    app()->instance('request', Request::create('/old?utm_source=letter'));

    $decision = (new UrlManagerRedirectResolver)->resolve((new Site)->forceFill(['id' => 1]), (new Language)->forceFill(['id' => 1]), '/old');

    expect($decision?->targetUrl)->toBe('/about?utm_source=letter#team');
});

it('puts the rest of the path before the query of a target', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/docs', targetUrl: '/guide?from=docs', matchType: RedirectMatchType::Prefix));

    expect(redirectGoesTo('/docs/install'))->toBe('/guide/install?from=docs');
});

it('still refuses a redirect that leads in a circle by way of capitals or a query', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/one', targetUrl: '/Two?x=1'));

    expect(fn () => UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/two', targetUrl: '/One')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/three', targetUrl: '/Three?x=1')))->toThrow(InvalidArgumentException::class)
        ->and(BuildRedirectImportPlanAction::run(new RedirectImportSourceData([
            ['source_url' => '/four', 'target_url' => '/Five?x=1'],
            ['source_url' => '/five', 'target_url' => '/four'],
        ]))->invalidRowNumbers)->toBe([1, 2]);
});

it('finds a redirect that was typed with an umlaut when a browser asks for it', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/über-uns', targetUrl: '/about'));
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/schülerhilfe', targetUrl: '/help', matchType: RedirectMatchType::Prefix));

    expect(redirectGoesTo('/%C3%BCber-uns'))->toBe('/about')
        ->and(redirectGoesTo('/sch%C3%BClerhilfe/mathe'))->toBe('/help/mathe');
});
