<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\RedirectImportSourceData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Fixtures\AssertUrlManagerScreenshotEnvironmentAction;
use Capell\UrlManager\Models\RedirectRule;

final class PrepareRedirectHealthScreenshotAction
{
    public function handle(): void
    {
        AssertUrlManagerScreenshotEnvironmentAction::run();

        $rules = [
            new RedirectRuleData('/screenshot-health/exact', '/guides', notes: 'Screenshot redirect health.'),
            new RedirectRuleData('/screenshot-health/prefix', '/docs', statusCode: 308, matchType: RedirectMatchType::Prefix, notes: 'Screenshot redirect health.'),
            new RedirectRuleData('/screenshot-health/gone', '', statusCode: 410, notes: 'Screenshot redirect health.'),
        ];

        $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData(array_map(
            static fn (RedirectRuleData $rule): array => [
                'source_url' => $rule->sourceUrl,
                'target_url' => $rule->targetUrl,
                'status_code' => $rule->statusCode,
                'match_type' => $rule->matchType->value,
                'notes' => $rule->notes,
            ],
            $rules,
        )));

        // The import plan snapshots these rows before the ownership check,
        // then revalidates all rows under its normal mutation lock.
        $existing = RedirectRule::query()->whereNull('site_id')->whereNull('language_id')
            ->whereIn('source_url', array_map(static fn (RedirectRuleData $rule): string => $rule->sourceUrl, $rules))
            ->get();
        foreach ($existing as $rule) {
            $definition = collect($rules)->first(static fn (RedirectRuleData $data): bool => $data->sourceUrl === $rule->source_url);
            abort_unless($definition instanceof RedirectRuleData
                && $rule->notes === $definition->notes
                && $rule->match_type === $definition->matchType
                && $rule->status_code === $definition->statusCode
                && $rule->target_url === $definition->targetUrl, 409);
        }

        // Existing hit counters remain untouched; only actual HTTP traffic populates them.
        ApplyRedirectImportPlanAction::run($plan);
    }
}
