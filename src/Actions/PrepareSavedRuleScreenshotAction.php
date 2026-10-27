<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\ScreenshotFixtures\FixtureState;
use Capell\UrlManager\Data\RedirectImportSourceData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Fixtures\AssertUrlManagerScreenshotEnvironmentAction;
use Capell\UrlManager\Models\RedirectRule;
use RuntimeException;

final class PrepareSavedRuleScreenshotAction
{
    public function handle(): void
    {
        AssertUrlManagerScreenshotEnvironmentAction::run();

        $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([[
            'source_url' => '/screenshot-saved-rule',
            'target_url' => '/guides',
            'status_code' => 301,
            'match_type' => 'exact',
            'notes' => 'Screenshot saved redirect.',
        ]]));
        $existing = RedirectRule::query()->where('source_url', '/screenshot-saved-rule')->get();
        abort_if($existing->count() > 1, 409);
        $rule = $existing->first();
        if ($rule instanceof RedirectRule) {
            try {
                FixtureState::assertOwned($rule, __FILE__);
            } catch (RuntimeException) {
                abort(409);
            }

            abort_unless($rule->site_id === null && $rule->language_id === null
                && $rule->target_url === '/guides' && $rule->status_code === 301
                && $rule->match_type === RedirectMatchType::Exact
                && $rule->status === RedirectRuleStatus::Active
                && $rule->notes === 'Screenshot saved redirect.', 409);

            return;
        }

        // The normal import path revalidates the snapshot under its graph lock.
        ApplyRedirectImportPlanAction::run($plan);
    }
}
