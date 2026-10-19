<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\ScreenshotFixtures\FixtureState;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Models\RedirectRule;

final class PrepareSavedRuleScreenshotAction
{
    public function handle(): void
    {
        $application = getenv('CAPELL_SCREENSHOT_APP_PATH');
        abort_unless(app()->environment(['local', 'testing'])
            && getenv('CAPELL_SCREENSHOT_FIXTURE') === 'record-state'
            && is_string($application)
            && realpath($application) === realpath(base_path())
                && (realpath(base_path()) === realpath(dirname(__DIR__, 4) . '/vendor/orchestra/testbench-core/laravel')
                    || str_starts_with((string) realpath(base_path()), dirname(__DIR__, 4) . '/tmp/testbench-skeletons/')) && auth()->check(), 403);

        require_once dirname(__DIR__, 4) . '/scripts/screenshots/FixtureState.php';
        FixtureState::boot();
        $existing = RedirectRule::query()->where('source_url', '/screenshot-saved-rule')->first();
        abort_unless($existing === null || $existing->notes === 'Screenshot saved redirect.', 409);

        UpsertRedirectRuleAction::run(new RedirectRuleData(
            sourceUrl: '/screenshot-saved-rule',
            targetUrl: '/guides',
            notes: 'Screenshot saved redirect.',
        ));
    }
}
