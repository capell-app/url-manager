<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Models\NotFoundOpportunity;
use Lorisleiva\Actions\Concerns\AsAction;

final class PruneNotFoundOpportunitiesAction
{
    use AsAction;

    public function handle(?int $olderThanDays = null): int
    {
        $days = max(1, $olderThanDays ?? (int) config('capell-url-manager.not_found.retention_days', 180));

        return NotFoundOpportunity::query()
            ->where('last_seen_at', '<', now()->subDays($days))
            ->delete();
    }
}
