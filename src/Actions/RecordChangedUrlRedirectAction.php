<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\ChangedUrlRedirectData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static RedirectRule|null run(ChangedUrlRedirectData $data)
 */
final class RecordChangedUrlRedirectAction
{
    use AsFake;
    use AsObject;

    public function handle(ChangedUrlRedirectData $data): ?RedirectRule
    {
        // Without a previous address a redirect has no source, so record
        // nothing rather than fail the caller's save.
        if (trim($data->previousUrl) === '') {
            return null;
        }

        $previousUrl = NormalizeManagedUrlAction::run($data->previousUrl);
        $currentUrl = NormalizeManagedUrlAction::run($data->currentUrl);

        if ($previousUrl === $currentUrl) {
            return null;
        }

        $this->retireReverseRedirects($previousUrl, $currentUrl, $data);

        $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
            sourceUrl: $previousUrl,
            targetUrl: $currentUrl,
            siteId: $data->siteId,
            languageId: $data->languageId,
            statusCode: $data->statusCode,
            status: $data->status,
            preserveQuery: $data->preserveQuery,
            notes: $data->notes,
            createdByUserId: $data->createdByUserId,
        ));

        $this->recordChildPrefixRedirects($previousUrl, $currentUrl, $data);

        return $redirectRule;
    }

    /**
     * A page that moves back to a URL it used to occupy would otherwise meet its
     * own earlier redirect, which points from the URL it now serves to the one it
     * just left and makes the new redirect a loop. Deactivate that reverse
     * redirect, keeping its record, so the page's address resolves to the page.
     */
    private function retireReverseRedirects(string $previousUrl, string $currentUrl, ChangedUrlRedirectData $data): void
    {
        resolve(RedirectGraphMutationMutex::class)->run(function () use ($previousUrl, $currentUrl, $data): void {
            $retired = RedirectRule::query()
                ->where('site_scope_key', $data->siteId ?? 0)
                ->where('language_scope_key', $data->languageId ?? 0)
                ->where('status', RedirectRuleStatus::Active->value)
                ->whereIn('match_type', [RedirectMatchType::Exact->value, RedirectMatchType::Prefix->value])
                ->where('source_hash', hash('sha256', $currentUrl))
                ->where('target_hash', hash('sha256', $previousUrl))
                ->update(['status' => RedirectRuleStatus::Inactive->value]);

            if ($retired > 0) {
                InvalidateRedirectRuleRuntimeCacheAction::run();
            }
        });
    }

    private function recordChildPrefixRedirects(string $previousUrl, string $currentUrl, ChangedUrlRedirectData $data): void
    {
        if (! (bool) config('capell-url-manager.redirects.create_prefix_redirect_on_parent_move', true)) {
            return;
        }

        if (! $this->looksLikeParentMove($previousUrl, $currentUrl)) {
            return;
        }

        UpsertRedirectRuleAction::run(new RedirectRuleData(
            sourceUrl: $previousUrl . '/',
            targetUrl: $currentUrl . '/',
            siteId: $data->siteId,
            languageId: $data->languageId,
            statusCode: $data->statusCode,
            matchType: RedirectMatchType::Prefix,
            status: $data->status,
            preserveQuery: $data->preserveQuery,
            notes: $data->notes,
            createdByUserId: $data->createdByUserId,
        ));
    }

    private function looksLikeParentMove(string $previousUrl, string $currentUrl): bool
    {
        $previousSegments = $this->segments($previousUrl);
        $currentSegments = $this->segments($currentUrl);

        return count($previousSegments) === count($currentSegments)
            && $previousSegments !== []
            && Collection::make($previousSegments)->slice(0, -1)->values()->all() === Collection::make($currentSegments)->slice(0, -1)->values()->all();
    }

    /**
     * @return list<string>
     */
    private function segments(string $url): array
    {
        return array_values(array_filter(explode('/', trim($url, '/')), static fn (string $segment): bool => $segment !== ''));
    }
}
