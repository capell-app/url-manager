<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Fixtures\AssertUrlManagerScreenshotEnvironmentAction;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Support\Facades\DB;

final class PrepareOpenOpportunityScreenshotAction
{
    public function handle(): void
    {
        AssertUrlManagerScreenshotEnvironmentAction::run();

        DB::transaction(static function (): void {
            $source = '/screenshot-missing-guide';
            $hash = hash('sha256', $source);
            abort_if(RedirectRule::query()->whereNull('site_id')->whereNull('language_id')
                ->where('source_hash', $hash)->exists(), 409);

            $existing = NotFoundOpportunity::query()->whereNull('site_id')->whereNull('language_id')
                ->where('source_hash', $hash)->lockForUpdate()->get();
            abort_if($existing->count() > 1, 409);
            $opportunity = $existing->first();
            if ($opportunity instanceof NotFoundOpportunity) {
                abort_unless($opportunity->source_url === $source
                    && $opportunity->status === NotFoundOpportunityStatus::Open
                    && $opportunity->redirect_rule_id === null
                    && $opportunity->suggested_target_url === '/guides'
                    && $opportunity->context === ['screenshot_fixture' => 'url-manager-conversion'], 409);

                return;
            }

            RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
                $source,
                suggestedTargetUrl: '/guides',
                context: ['screenshot_fixture' => 'url-manager-conversion'],
            ));
        });
    }
}
