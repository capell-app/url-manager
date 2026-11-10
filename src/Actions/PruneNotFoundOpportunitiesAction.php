<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Models\NotFoundOpportunity;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static int run(?int $olderThanDays = null) */
final class PruneNotFoundOpportunitiesAction
{
    use AsFake;
    use AsObject;

    public function handle(?int $olderThanDays = null): int
    {
        $configuredDays = config('capell-url-manager.not_found.retention_days', 180);
        $days = max(1, $olderThanDays ?? (is_int($configuredDays) ? $configuredDays : 180));

        // Hold the capacity row while deleting, so the freed slots are counted
        // before any new missed URL can claim one.
        return DB::transaction(static function () use ($days): int {
            RecordNotFoundOpportunityAction::lockCapacity();

            $deleted = NotFoundOpportunity::query()
                ->where('last_seen_at', '<', now()->subDays($days))
                ->delete();

            RecordNotFoundOpportunityAction::resyncCapacity();

            // Also repair rows a language delete left on a stale scope key.
            ReconcileNotFoundOpportunityLanguagesAction::run();

            return is_int($deleted) ? $deleted : 0;
        });
    }
}
