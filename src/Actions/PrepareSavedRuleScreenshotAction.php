<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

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
            && realpath($application) === realpath(base_path()) && auth()->check(), 403);
        $existing = RedirectRule::query()->where('source_url', '/screenshot-saved-rule')->first();
        abort_unless($existing === null || $existing->notes === 'Screenshot saved redirect.', 409);

        UpsertRedirectRuleAction::run(new RedirectRuleData(
            sourceUrl: '/screenshot-saved-rule',
            targetUrl: '/guides',
            notes: 'Screenshot saved redirect.',
        ));
    }
}
