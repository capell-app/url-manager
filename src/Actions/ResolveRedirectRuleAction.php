<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\RedirectResolutionData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectTargetHostGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static RedirectResolutionData|null run(string $requestUrl, ?int $siteId = null, ?int $languageId = null, bool $recordHit = true, ?string $refererUrl = null, ?string $userAgent = null, ?string $ipAddress = null, ?int $statusCode = null)
 */
final class ResolveRedirectRuleAction
{
    use AsFake;
    use AsObject;

    private const string REGEX_CACHE_SHAPE = 'v2-array';

    public function handle(
        string $requestUrl,
        ?int $siteId = null,
        ?int $languageId = null,
        bool $recordHit = true,
        ?string $refererUrl = null,
        ?string $userAgent = null,
        ?string $ipAddress = null,
        ?int $statusCode = null,
    ): ?RedirectResolutionData {
        $sourceUrl = NormalizeManagedUrlAction::run($requestUrl);
        $redirectRule = $this->findExactRule($sourceUrl, $siteId, $languageId, $statusCode)
            ?? $this->findPrefixRule($sourceUrl, $siteId, $languageId, $statusCode)
            ?? $this->findRegexRule($sourceUrl, $siteId, $languageId, $statusCode);

        if (! $redirectRule instanceof RedirectRule) {
            return null;
        }

        $resolvedTargetUrl = $this->targetUrl($redirectRule, $sourceUrl);

        // Defence in depth: the save-time host allowlist only sees the literal
        // rule template. A regex target template may contain backreferences
        // (e.g. "https://$1.example/") whose host only becomes concrete once the
        // backreference is substituted at request time. Re-validate the resolved
        // absolute target host here and refuse to honour off-allowlist hosts.
        if (! RedirectTargetHostGuard::isAllowedTargetUrl($resolvedTargetUrl)) {
            return null;
        }

        // Runtime self-redirect guard: a regex rule whose substituted target
        // resolves back to the same request URL would loop indefinitely. The
        // save-time guard skips regex rules (their template never equals the
        // pattern literally), so guard against it at the point of redirecting.
        // Only relative targets can collide with the (relative) source URL.
        if (
            $resolvedTargetUrl !== ''
            && $redirectRule->status_code !== 410
            && parse_url($resolvedTargetUrl, PHP_URL_HOST) === null
            && NormalizeManagedUrlAction::run($resolvedTargetUrl) === $sourceUrl
        ) {
            return null;
        }

        if ($recordHit) {
            $this->recordHit($redirectRule, $sourceUrl, $refererUrl, $userAgent, $ipAddress);
        }

        return new RedirectResolutionData(
            redirectRuleId: $redirectRule->id,
            sourceUrl: $redirectRule->source_url,
            targetUrl: $resolvedTargetUrl,
            statusCode: $redirectRule->status_code,
            matchType: $redirectRule->match_type,
            preserveQuery: $redirectRule->preserve_query,
        );
    }

    private function findExactRule(string $sourceUrl, ?int $siteId, ?int $languageId, ?int $statusCode): ?RedirectRule
    {
        /** @var RedirectRule|null $redirectRule */
        $redirectRule = $this->baseRuleQuery($siteId, $languageId, $statusCode)
            ->where('match_type', RedirectMatchType::Exact->value)
            ->where('source_hash', hash('sha256', $sourceUrl))
            ->first();

        return $redirectRule;
    }

    private function findPrefixRule(string $sourceUrl, ?int $siteId, ?int $languageId, ?int $statusCode): ?RedirectRule
    {
        $prefixCandidates = $this->prefixCandidates($sourceUrl);

        if ($prefixCandidates === []) {
            return null;
        }

        /** @var RedirectRule|null $redirectRule */
        $redirectRule = $this->baseRuleQuery($siteId, $languageId, $statusCode)
            ->where('match_type', RedirectMatchType::Prefix->value)
            ->whereIn('source_url', $prefixCandidates)
            ->orderByDesc('priority')
            ->orderByRaw('LENGTH(source_url) DESC')
            ->first();

        return $redirectRule;
    }

    private function findRegexRule(string $sourceUrl, ?int $siteId, ?int $languageId, ?int $statusCode): ?RedirectRule
    {
        return $this->regexRuleCandidates($siteId, $languageId, $statusCode)
            ->first(fn (RedirectRule $candidateRule): bool => @preg_match($candidateRule->source_url, $sourceUrl) === 1);
    }

    /**
     * @return Collection<int, RedirectRule>
     */
    private function regexRuleCandidates(?int $siteId, ?int $languageId, ?int $statusCode): Collection
    {
        $version = Cache::rememberForever(
            InvalidateRedirectRuleRuntimeCacheAction::VERSION_KEY,
            static fn (): string => 'initial',
        );
        $cacheKey = implode(':', [
            'capell-url-manager.redirects.regex-rules',
            // Cache-shape version: entries now store plain attribute arrays, not
            // hydrated Eloquent models. The token bypasses any legacy entry that
            // cached model objects, which unserialize to __PHP_Incomplete_Class
            // once the autoload map shifts.
            self::REGEX_CACHE_SHAPE,
            is_string($version) ? $version : 'initial',
            $siteId ?? 'global',
            $languageId ?? 'global',
            $statusCode ?? 'any',
        ]);
        $ttlSeconds = $this->positiveConfigInteger('capell-url-manager.redirects.regex.cache_ttl_seconds', 300);

        // Cache serialization-stable attribute arrays rather than model objects,
        // then rehydrate RedirectRule instances after reading from cache.
        $cachedAttributes = Cache::remember(
            $cacheKey,
            now()->addSeconds($ttlSeconds),
            fn (): array => $this->baseRuleQuery($siteId, $languageId, $statusCode)
                ->where('match_type', RedirectMatchType::Regex->value)
                ->orderByDesc('priority')
                ->orderBy('id')
                ->limit($this->positiveConfigInteger('capell-url-manager.redirects.regex.max_rules_checked', 100))
                ->get()
                ->map(static fn (RedirectRule $rule): array => $rule->getAttributes())
                ->all(),
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = is_array($cachedAttributes) ? array_values(array_filter($cachedAttributes, 'is_array')) : [];

        /** @var Collection<int, RedirectRule> $rules */
        $rules = RedirectRule::hydrate($rows);

        return $rules;
    }

    private function positiveConfigInteger(string $key, int $default): int
    {
        $value = config($key, $default);

        return max(1, is_int($value) ? $value : $default);
    }

    /**
     * @return Builder<RedirectRule>
     */
    private function baseRuleQuery(?int $siteId, ?int $languageId, ?int $statusCode): Builder
    {
        return RedirectRule::query()
            ->where('status', RedirectRuleStatus::Active->value)
            ->when($statusCode !== null, fn (Builder $query): Builder => $query->where('status_code', $statusCode))
            ->where(function (Builder $query) use ($siteId): void {
                $query->whereNull('site_id')
                    ->when($siteId !== null, fn (Builder $query): Builder => $query->orWhere('site_id', $siteId));
            })
            ->where(function (Builder $query) use ($languageId): void {
                $query->whereNull('language_id')
                    ->when($languageId !== null, fn (Builder $query): Builder => $query->orWhere('language_id', $languageId));
            })
            ->orderByRaw('site_id IS NULL')
            ->orderByRaw('language_id IS NULL')
            ->orderByDesc('priority');
    }

    private function targetUrl(RedirectRule $redirectRule, string $sourceUrl): string
    {
        if ($redirectRule->match_type === RedirectMatchType::Prefix) {
            return $redirectRule->target_url . mb_substr($sourceUrl, mb_strlen($redirectRule->source_url));
        }

        if ($redirectRule->match_type === RedirectMatchType::Regex) {
            $resolvedTargetUrl = @preg_replace($redirectRule->source_url, $redirectRule->target_url, $sourceUrl, 1);

            return is_string($resolvedTargetUrl) ? $resolvedTargetUrl : $redirectRule->target_url;
        }

        return $redirectRule->target_url;
    }

    private function recordHit(
        RedirectRule $redirectRule,
        string $sourceUrl,
        ?string $refererUrl,
        ?string $userAgent,
        ?string $ipAddress,
    ): void {
        $record = static function () use ($redirectRule, $sourceUrl, $refererUrl, $userAgent, $ipAddress): void {
            if ((bool) config('capell-url-manager.hit_recording.queue', false)) {
                RecordRedirectHitAction::dispatch($redirectRule, $sourceUrl, $refererUrl, $userAgent, $ipAddress);

                return;
            }

            RecordRedirectHitAction::run($redirectRule, $sourceUrl, $refererUrl, $userAgent, $ipAddress);
        };

        if ((bool) config('capell-url-manager.hit_recording.defer', true) && app() instanceof Application) {
            app()->terminating($record);

            return;
        }

        $record();
        $redirectRule->refresh();
    }

    /**
     * @return list<string>
     */
    private function prefixCandidates(string $sourceUrl): array
    {
        $segments = array_values(array_filter(explode('/', trim($sourceUrl, '/')), static fn (string $segment): bool => $segment !== ''));
        $candidates = ['/'];
        $current = '';

        foreach ($segments as $segment) {
            $current .= '/' . $segment;
            $candidates[] = $current;
        }

        return array_reverse($candidates);
    }
}
