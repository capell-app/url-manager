<?php

declare(strict_types=1);

use Capell\Core\Events\PageUrlChanged;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Listeners\RecordRedirectForChangedPageUrl;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Illuminate\Support\Facades\Cache;

/** Follows the redirects of site 1 as a browser does, up to a circle. */
function urlManagerVisitorsEndAt(string $address, string $page): string
{
    $seen = [];

    // A page that exists is shown; no redirect made for its address is asked.
    while ($address !== $page) {
        if (in_array($address, $seen, true)) {
            return 'a circle';
        }

        $seen[] = $address;
        $resolution = ResolveRedirectRuleAction::run($address, 1, 1, recordHit: false);

        if ($resolution === null) {
            return 'not found';
        }

        $address = $resolution->targetUrl;
    }

    return $address;
}

function urlManagerRenamePage(string $from, string $to): void
{
    (new RecordRedirectForChangedPageUrl)->handle(new PageUrlChanged(
        page_url_id: 10,
        page_id: 20,
        site_id: 1,
        language_id: 1,
        old_url: $from,
        new_url: $to,
    ));
}

it('sends every earlier address to the page when it comes back to its first one by way of others', function (): void {
    urlManagerRenamePage('/about', '/about-us');
    urlManagerRenamePage('/about-us', '/who-we-are');
    urlManagerRenamePage('/who-we-are', '/about');

    expect(urlManagerVisitorsEndAt('/about-us', '/about'))->toBe('/about')
        ->and(urlManagerVisitorsEndAt('/who-we-are', '/about'))->toBe('/about')
        // Addresses beneath the page that never existed are not found, and do not go round.
        ->and(urlManagerVisitorsEndAt('/about/never-there', '/about'))->toBe('not found');
});

it('sends the old address to the page when the new address already had a redirect for every site', function (string $target): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/team', targetUrl: $target));

    urlManagerRenamePage('/people', '/team');

    expect(urlManagerVisitorsEndAt('/people', '/team'))->toBe('/team');
})->with(['back to the old address' => '/people', 'to another page' => '/summer-offer']);

it('takes a redirect out of use that leads back to the page, also when its target was typed with capitals', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: '/about', targetUrl: '/About-Us', siteId: 1, languageId: 1));

    urlManagerRenamePage('/about-us', '/about');

    expect(RedirectRule::query()->where('source_url', '/about')->where('match_type', 'exact')->sole()->status)->toBe(RedirectRuleStatus::Inactive)
        ->and(urlManagerVisitorsEndAt('/about-us', '/about'))->toBe('/about');
});

it('keeps the save of a page when its redirect cannot be made', function (): void {
    config(['capell-url-manager.import.lock_wait_seconds' => 1]);
    $lock = Cache::lock(RedirectGraphMutationMutex::KEY, 30);
    $lock->get();

    urlManagerRenamePage('/before', '/after');

    $lock->release();

    expect(RedirectRule::query()->count())->toBe(0);
});
