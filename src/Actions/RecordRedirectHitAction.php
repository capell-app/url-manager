<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Models\RedirectHit;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsJob;
use Lorisleiva\Actions\Concerns\AsObject;

final class RecordRedirectHitAction
{
    use AsFake;
    use AsJob;
    use AsObject;

    public function handle(
        RedirectRule $redirectRule,
        string $requestUrl,
        ?string $refererUrl = null,
        ?string $userAgent = null,
        ?string $ipAddress = null,
    ): RedirectHit {
        $hitAt = now();

        /** @var RedirectHit $redirectHit */
        $redirectHit = $redirectRule->hits()->create([
            'request_url' => mb_substr($requestUrl, 0, 2048),
            'referer_url' => $refererUrl === null ? null : mb_substr($refererUrl, 0, 2048),
            'user_agent_hash' => $this->nullableHash($userAgent),
            'ip_hash' => $this->nullableHash($ipAddress),
            'hit_at' => $hitAt,
        ]);

        RedirectRule::query()
            ->whereKey($redirectRule->getKey())
            ->update([
                'hit_count' => DB::raw('COALESCE(hit_count, 0) + 1'),
                'last_hit_at' => $hitAt,
            ]);

        $redirectRule->refresh();

        return $redirectHit;
    }

    private function nullableHash(?string $value): ?string
    {
        return $value === null || $value === '' ? null : hash('sha256', $value);
    }
}
