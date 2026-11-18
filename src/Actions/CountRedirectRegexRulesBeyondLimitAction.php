<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Regex rules are checked one by one, so each request checks at most
 * `redirects.regex.max_rules_checked` of them (highest priority first) for its
 * site and language. A rule past that count is stored and shown as active, yet
 * never matches. This reports where that happens so it is never silent.
 */
final class CountRedirectRegexRulesBeyondLimitAction
{
    use AsFake;
    use AsObject;

    public static function limit(): int
    {
        $value = config('capell-url-manager.redirects.regex.max_rules_checked', 100);

        return max(1, is_int($value) ? $value : 100);
    }

    /**
     * The active regex rules a request in this site and language would consider.
     */
    public function poolSize(?int $siteId, ?int $languageId): int
    {
        return RedirectRule::query()
            ->where('status', RedirectRuleStatus::Active->value)
            ->where('match_type', RedirectMatchType::Regex->value)
            ->where(fn (Builder $query): Builder => $query->whereNull('site_id')
                ->when($siteId !== null, fn (Builder $query): Builder => $query->orWhere('site_id', $siteId)))
            ->where(fn (Builder $query): Builder => $query->whereNull('language_id')
                ->when($languageId !== null, fn (Builder $query): Builder => $query->orWhere('language_id', $languageId)))
            ->count();
    }

    /**
     * How many active regex rules a request in this scope never reaches.
     */
    public function handle(?int $siteId, ?int $languageId): int
    {
        return max(0, $this->poolSize($siteId, $languageId) - self::limit());
    }

    /**
     * Every stored scope whose own active regex rules already exceed the limit.
     *
     * @return list<array{site_id: int|null, language_id: int|null, count: int}>
     */
    public function scopesOverLimit(): array
    {
        $scopes = RedirectRule::query()
            ->where('status', RedirectRuleStatus::Active->value)
            ->where('match_type', RedirectMatchType::Regex->value)
            ->selectRaw('site_id, language_id, COUNT(*) as aggregate')
            ->groupBy('site_id', 'language_id')
            ->get();

        $overLimit = [];

        foreach ($scopes as $scope) {
            $siteId = is_numeric($scope->getAttribute('site_id')) ? (int) $scope->getAttribute('site_id') : null;
            $languageId = is_numeric($scope->getAttribute('language_id')) ? (int) $scope->getAttribute('language_id') : null;
            $pool = $this->poolSize($siteId, $languageId);

            if ($pool > self::limit()) {
                $overLimit[] = ['site_id' => $siteId, 'language_id' => $languageId, 'count' => $pool];
            }
        }

        return $overLimit;
    }
}
