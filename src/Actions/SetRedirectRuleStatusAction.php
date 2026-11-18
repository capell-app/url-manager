<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SetRedirectRuleStatusAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly RedirectGraphMutationMutex $graphMutex,
    ) {}

    /**
     * Activating a rule is held to the same loop and chain checks as saving
     * one, because a rule saved while inactive was never checked against the
     * rules that became active after it. Every rule is checked before any is
     * changed, so a refused bulk activation leaves all of them as they were.
     *
     * @param  RedirectRule|Collection<int, RedirectRule>  $redirectRules
     *
     * @throws InvalidArgumentException when activating a rule would form a redirect loop
     */
    public function handle(RedirectRule|Collection $redirectRules, RedirectRuleStatus $status): int
    {
        return $this->graphMutex->run(function () use ($redirectRules, $status): int {
            $collection = $redirectRules instanceof RedirectRule ? collect([$redirectRules]) : $redirectRules;
            $updated = 0;

            $changing = $collection
                ->filter(fn (RedirectRule $redirectRule): bool => $redirectRule->status !== $status)
                ->values();

            $attributes = $status === RedirectRuleStatus::Active
                ? $changing->mapWithKeys(fn (RedirectRule $redirectRule): array => [$redirectRule->id => $this->activationAttributes($redirectRule)])
                : collect();

            $changing->each(function (RedirectRule $redirectRule) use ($status, $attributes, &$updated): void {
                $redirectRule->forceFill([...($attributes->get($redirectRule->id) ?? []), 'status' => $status->value])->save();
                $updated++;
            });

            if ($updated > 0) {
                InvalidateRedirectRuleRuntimeCacheAction::run();
            }

            return $updated;
        });
    }

    /**
     * @return array<string, string>
     */
    private function activationAttributes(RedirectRule $redirectRule): array
    {
        // Regex sources are patterns, so their targets cannot be followed as URLs.
        if ($redirectRule->match_type === RedirectMatchType::Regex) {
            return [];
        }

        $prepared = PrepareRedirectRuleDataAction::run(new RedirectRuleData(
            sourceUrl: $redirectRule->source_url,
            targetUrl: $redirectRule->target_url,
            siteId: $redirectRule->site_id,
            languageId: $redirectRule->language_id,
            statusCode: $redirectRule->status_code,
            matchType: $redirectRule->match_type,
            priority: $redirectRule->priority,
        ), $redirectRule->id);

        // A rule joining a chain is stored pointing at the final destination,
        // exactly as it would have been had it been saved while active.
        return $prepared->targetUrl === '' ? [] : ['target_url' => $prepared->targetUrl, 'target_hash' => hash('sha256', $prepared->targetUrl)];
    }
}
