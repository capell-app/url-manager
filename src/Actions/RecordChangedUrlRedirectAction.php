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
            targetIsPage: true,
        ));

        $this->recordChildPrefixRedirects($previousUrl, $currentUrl, $data);

        return $redirectRule;
    }

    /**
     * A page that moves back to an address it had before, also by way of others, meets its own
     * earlier redirect there. That one sends the address the page now has to one it has left, and
     * with the new redirect the two would lead in a circle. Deactivate it, keeping its record, so
     * the page's address resolves to the page.
     */
    private function retireReverseRedirects(string $previousUrl, string $currentUrl, ChangedUrlRedirectData $data): void
    {
        resolve(RedirectGraphMutationMutex::class)->run(function () use ($previousUrl, $currentUrl, $data): void {
            $retired = 0;

            foreach ([RedirectMatchType::Exact, RedirectMatchType::Prefix] as $matchType) {
                $redirectRule = $this->activeRule($matchType, $currentUrl, $data);

                if ($redirectRule instanceof RedirectRule && $this->leadsTo($redirectRule, $previousUrl, $data)) {
                    $redirectRule->forceFill(['status' => RedirectRuleStatus::Inactive->value])->save();
                    $retired++;
                }
            }

            if ($retired > 0) {
                InvalidateRedirectRuleRuntimeCacheAction::run();
            }
        });
    }

    /** Whether a visitor sent on by this redirect, and by those after it, comes to the address. */
    private function leadsTo(RedirectRule $redirectRule, string $address, ChangedUrlRedirectData $data): bool
    {
        $seen = [];

        while (! in_array($redirectRule->source_url, $seen, true)) {
            // A target keeps its capitals, query and anchor; addresses are compared without them.
            $target = $redirectRule->target_url === '' ? '' : NormalizeManagedUrlAction::run($redirectRule->target_url, allowAbsolute: true);

            if ($target === $address) {
                return true;
            }

            $seen[] = $redirectRule->source_url;
            $next = $this->activeRule($redirectRule->match_type, $target, $data);

            if (! $next instanceof RedirectRule) {
                return false;
            }

            $redirectRule = $next;
        }

        return false;
    }

    private function activeRule(RedirectMatchType $matchType, string $sourceUrl, ChangedUrlRedirectData $data): ?RedirectRule
    {
        /** @var RedirectRule|null $redirectRule */
        $redirectRule = RedirectRule::query()
            ->where('site_scope_key', $data->siteId ?? 0)
            ->where('language_scope_key', $data->languageId ?? 0)
            ->where('status', RedirectRuleStatus::Active->value)
            ->where('match_type', $matchType->value)
            ->where('source_hash', hash('sha256', $sourceUrl))
            ->first();

        return $redirectRule;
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
