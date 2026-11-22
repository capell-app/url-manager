<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Actions\SiteDomains\ResolveSiteDomainAction;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Data\SeoSuiteBrokenLinkImportResultData;
use Capell\UrlManager\Exceptions\NotFoundOpportunityCapacityReachedException;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Turns SEO Checks's failed link checks into 404 opportunities. Only links that
 * point at this install (a relative path, the application host or a served site
 * domain) are imported: a dead link to another website is not a missing page here
 * and a redirect on this site cannot fix it. Imported rows count no visits, so
 * running the import again never inflates hit counts.
 *
 * The import reads only links on pages of sites the actor may manage. Each
 * opportunity is recorded against the site the link points at: a relative link
 * (or one to the application host) belongs to the linking page's site, and an
 * absolute link belongs to the site that serves its domain. A link to a site the
 * actor may not manage is skipped, as is a URL that cannot be read as a path; both
 * are counted. The import walks every matching link in id order in batches, so a
 * large link table is imported completely.
 *
 * @method static SeoSuiteBrokenLinkImportResultData run(SiteAccess $access, ?int $siteId = null, ?int $languageId = null, int $batchSize = 500)
 */
final class ImportSeoSuiteBrokenLinksAction
{
    use AsFake;
    use AsObject;

    public static function isAvailable(): bool
    {
        return CapellCore::isPackageAvailable('capell-app/seo-suite') && Schema::hasTable(TableName::resolve('broken_links'));
    }

    public function handle(SiteAccess $access, ?int $siteId = null, ?int $languageId = null, int $batchSize = 500): SeoSuiteBrokenLinkImportResultData
    {
        if (! CapellCore::isPackageAvailable('capell-app/seo-suite')) {
            return new SeoSuiteBrokenLinkImportResultData(created: 0, alreadyTracked: 0, capacityReached: false, skippedInvalid: 0, skippedOtherSite: 0);
        }

        if (! self::isAvailable()) {
            return new SeoSuiteBrokenLinkImportResultData(created: 0, alreadyTracked: 0, capacityReached: false, skippedInvalid: 0, skippedOtherSite: 0);
        }

        throw_if(
            $siteId !== null && ! $access->canSiteId($siteId),
            AuthorizationException::class,
            __('capell-url-manager::validation.site_not_authorised'),
        );

        /** @var class-string<Model> $modelClass */
        $modelClass = 'Capell\\SeoSuite\\Models\\BrokenLink';
        $brokenLinkTable = (new $modelClass)->getTable();
        $pageTable = (new Page)->getTable();
        $sites = Site::query()->excludingPreview()->with('siteDomains')->get();
        $applicationHost = $this->applicationHost();
        $created = 0;
        $alreadyTracked = 0;
        $skippedInvalid = 0;
        $skippedOtherSite = 0;
        $capacityReached = false;

        // Pages carry the site; the actor's site scope decides which links are read.
        $pages = $access->scope(Page::query()->withoutGlobalScopes(), $pageTable . '.site_id')
            ->when($siteId !== null, static fn (Builder $query): Builder => $query->where($pageTable . '.site_id', $siteId))
            ->select([$pageTable . '.id', $pageTable . '.site_id']);

        $modelClass::query()
            ->joinSub($pages, 'capell_import_pages', 'capell_import_pages.id', '=', $brokenLinkTable . '.page_id')
            ->where($brokenLinkTable . '.http_status', '>=', 400)
            ->select([$brokenLinkTable . '.*', 'capell_import_pages.site_id as capell_import_site_id'])
            ->chunkById(max(1, $batchSize), function (Collection $brokenLinks) use ($access, $languageId, $sites, $applicationHost, &$created, &$alreadyTracked, &$skippedInvalid, &$skippedOtherSite, &$capacityReached): bool {
                foreach ($brokenLinks as $brokenLink) {
                    if (! $brokenLink instanceof Model) {
                        continue;
                    }

                    $targetUrl = $brokenLink->getAttribute('target_url');
                    $target = is_string($targetUrl) ? $this->target(trim($targetUrl), $sites, $applicationHost) : null;

                    if ($target === null) {
                        // Another website: a redirect on this install cannot fix it.
                        continue;
                    }

                    if ($target === false) {
                        $skippedInvalid++;

                        continue;
                    }

                    $linkingSiteId = $this->nullableInt($brokenLink->getAttribute('capell_import_site_id'));
                    $destinationSiteId = $target['siteId'] ?? $linkingSiteId;

                    if ($destinationSiteId === null ? ! $access->isGlobal() : ! $access->canSiteId($destinationSiteId)) {
                        $skippedOtherSite++;

                        continue;
                    }

                    try {
                        $opportunity = $this->record(new NotFoundOpportunityData(
                            sourceUrl: $target['path'],
                            siteId: $destinationSiteId,
                            languageId: $destinationSiteId === $linkingSiteId ? $languageId : null,
                            context: [
                                'source' => 'seo_suite_broken_link',
                                'broken_link_id' => (int) $brokenLink->getKey(),
                                'page_id' => $this->nullableInt($brokenLink->getAttribute('page_id')),
                                'http_status' => $this->nullableInt($brokenLink->getAttribute('http_status')),
                            ],
                            countsAsHit: false,
                        ));
                    } catch (NotFoundOpportunityCapacityReachedException) {
                        // The table is full: later links cannot be recorded either.
                        $capacityReached = true;

                        return false;
                    }

                    if ($opportunity === null) {
                        $skippedInvalid++;

                        continue;
                    }

                    if ($opportunity->wasRecentlyCreated) {
                        $created++;
                    } else {
                        $alreadyTracked++;
                    }
                }

                return true;
            }, $brokenLinkTable . '.id', 'id');

        return new SeoSuiteBrokenLinkImportResultData(
            created: $created,
            alreadyTracked: $alreadyTracked,
            capacityReached: $capacityReached,
            skippedInvalid: $skippedInvalid,
            skippedOtherSite: $skippedOtherSite,
        );
    }

    /**
     * Records one link; a URL the normaliser refuses is skipped, never aborting
     * the rest of the import.
     */
    private function record(NotFoundOpportunityData $data): ?NotFoundOpportunity
    {
        try {
            return RecordNotFoundOpportunityAction::run($data);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The path a link points at on this install and the site that serves it.
     * null: a link to another website (not imported). false: a link to this
     * install that cannot be read as a path (skipped and counted).
     *
     * @param  Collection<int, Site>  $sites
     * @return array{path: string, siteId: int|null}|false|null
     */
    private function target(string $url, Collection $sites, ?string $applicationHost): array|false|null
    {
        if ($url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            if (str_starts_with($url, '//')) {
                return null;
            }

            return ['path' => $url, 'siteId' => null];
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : null;
        $host = isset($parts['host']) ? strtolower($parts['host']) : null;

        if (! in_array($scheme, ['http', 'https'], true) || $host === null || $host === '') {
            return null;
        }

        try {
            $request = SiteRequestTargetData::fromUrl($url);
        } catch (InvalidArgumentException) {
            return false;
        }

        // The full origin and path decide the site, so sites that share a host
        // (told apart by scheme, port or mounted path) are never confused.
        $resolution = ResolveSiteDomainAction::run($request, $sites);

        // A wildcard domain answers to any host, so it proves nothing about an
        // absolute link: only the application's own host is local to it.
        $isConcreteDomain = $resolution !== null && $resolution->siteDomain->getRawOriginal('domain') !== null;

        if (! $isConcreteDomain && $host !== $applicationHost) {
            return null;
        }

        // A link to a site's root has no path; it is the home page, "/".
        $path = $resolution === null ? $request->path : $resolution->relativePath;
        $query = $request->rawQuery !== '' ? '?' . $request->rawQuery : '';
        $siteId = $resolution === null ? null : $this->nullableInt($resolution->siteDomain->site_id);

        return ['path' => $path . $query, 'siteId' => $siteId];
    }

    private function applicationHost(): ?string
    {
        $appUrl = config('app.url');
        $host = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : null;
    }
}
