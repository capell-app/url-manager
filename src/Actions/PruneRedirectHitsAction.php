<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Models\RedirectHit;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static int run(?int $olderThanDays = null) */
final class PruneRedirectHitsAction
{
    use AsFake;
    use AsObject;

    public function handle(?int $olderThanDays = null): int
    {
        $configuredDays = config('capell-url-manager.hit_recording.retention_days', 365);
        $days = max(1, $olderThanDays ?? (is_int($configuredDays) ? $configuredDays : 365));
        $cutoff = now()->subDays($days);

        $deleted = RedirectHit::query()
            ->where('hit_at', '<', $cutoff)
            ->delete();

        return is_int($deleted) ? $deleted : 0;
    }
}
