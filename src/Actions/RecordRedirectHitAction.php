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
            'referer_url' => NormalizeReferrerUrlAction::run($refererUrl),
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
        if ($value === null || $value === '') {
            return null;
        }

        // Keyed, so a leaked table cannot be reversed by hashing candidate addresses or user agents.
        $key = config('app.key');

        return hash_hmac('sha256', $value, is_string($key) ? $key : '');
    }
}
