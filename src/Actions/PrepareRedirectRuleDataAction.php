<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\PreparedRedirectRuleData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectTargetHostGuard;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static PreparedRedirectRuleData run(RedirectRuleData $data, ?int $ignoredRuleId = null)
 */
final class PrepareRedirectRuleDataAction
{
    use AsFake;
    use AsObject;

    public function handle(RedirectRuleData $data, ?int $ignoredRuleId = null): PreparedRedirectRuleData
    {
        $sourceUrl = $data->matchType === RedirectMatchType::Regex
            ? $this->normalizeRegexSource($data->sourceUrl)
            : NormalizeManagedUrlAction::run($data->sourceUrl);

        $this->assertAllowedStatusCode($data->statusCode);

        if ($data->statusCode === 410) {
            return new PreparedRedirectRuleData(
                sourceUrl: $sourceUrl,
                targetUrl: '',
                priority: $this->boundedPriority($data->priority),
            );
        }

        $targetUrl = $this->targetAsWritten($data->targetUrl);
        $this->assertAllowedTargetUrl($targetUrl);
        $this->assertNotSelfRedirect($data->matchType, $sourceUrl, $targetUrl);
        $this->assertPrefixTargetOutsideSource($data->matchType, $sourceUrl, $targetUrl);
        $targetUrl = $this->resolveFinalTargetUrl($sourceUrl, $targetUrl, $data, $ignoredRuleId);
        $this->assertAllowedTargetUrl($targetUrl);
        $this->assertNotSelfRedirect($data->matchType, $sourceUrl, $targetUrl);

        return new PreparedRedirectRuleData(
            sourceUrl: $sourceUrl,
            targetUrl: $targetUrl,
            priority: $this->boundedPriority($data->priority),
        );
    }

    public function normalizeRegexSource(string $sourceUrl): string
    {
        $sourceUrl = trim($sourceUrl);
        $maxLength = max(1, (int) config('capell-url-manager.redirects.regex.max_pattern_length', 512));

        throw_if($sourceUrl === '', InvalidArgumentException::class, __('capell-url-manager::validation.regex_required'));
        throw_if(mb_strlen($sourceUrl) > $maxLength, InvalidArgumentException::class, __('capell-url-manager::validation.regex_too_long', ['max' => $maxLength]));
        throw_if(@preg_match($sourceUrl, '') === false, InvalidArgumentException::class, __('capell-url-manager::validation.regex_invalid'));

        return $sourceUrl;
    }

    /**
     * Visitors are sent to the target as it is written: a file answers only to its own capitals, and a query or an
     * anchor is there on purpose. Only the slash at the end of the path goes, as for every address here.
     */
    private function targetAsWritten(string $targetUrl): string
    {
        // Refuses what cannot be read as an address.
        NormalizeManagedUrlAction::run($targetUrl, allowAbsolute: true);

        $targetUrl = trim($targetUrl);
        $pathEnd = strcspn($targetUrl, '?#');
        $path = substr($targetUrl, 0, $pathEnd);

        return ($path === '/' ? '/' : rtrim($path, '/')) . substr($targetUrl, $pathEnd);
    }

    /** The target in the form in which addresses are compared. */
    private function comparable(string $targetUrl): string
    {
        return NormalizeManagedUrlAction::run($targetUrl, allowAbsolute: true);
    }

    private function assertAllowedStatusCode(int $statusCode): void
    {
        $allowedStatusCodes = $this->allowedStatusCodes();

        throw_unless(in_array($statusCode, $allowedStatusCodes, true), InvalidArgumentException::class, __('capell-url-manager::validation.status_code_invalid'));
    }

    private function assertAllowedTargetUrl(string $targetUrl): void
    {
        if (RedirectTargetHostGuard::isAllowedTargetUrl($targetUrl)) {
            return;
        }

        $host = parse_url($targetUrl, PHP_URL_HOST);

        throw new InvalidArgumentException((string) __('capell-url-manager::validation.absolute_target_host_not_allowed', ['host' => is_string($host) ? $host : '']));
    }

    private function assertNotSelfRedirect(RedirectMatchType $matchType, string $sourceUrl, string $targetUrl): void
    {
        throw_if($matchType !== RedirectMatchType::Regex && $sourceUrl === $this->comparable($targetUrl), InvalidArgumentException::class, __('capell-url-manager::validation.self_redirect'));
    }

    /**
     * A prefix rule whose target sits inside its own source prefix feeds its
     * output back into itself, so every redirected request matches again.
     */
    private function assertPrefixTargetOutsideSource(RedirectMatchType $matchType, string $sourceUrl, string $targetUrl): void
    {
        if ($matchType !== RedirectMatchType::Prefix || parse_url($targetUrl, PHP_URL_HOST) !== null) {
            return;
        }

        $targetPath = parse_url($this->comparable($targetUrl), PHP_URL_PATH);

        throw_if(
            is_string($targetPath) && ($targetPath === $sourceUrl || str_starts_with($targetPath, rtrim($sourceUrl, '/') . '/')),
            InvalidArgumentException::class,
            __('capell-url-manager::validation.redirect_loop'),
        );
    }

    private function resolveFinalTargetUrl(string $sourceUrl, string $targetUrl, RedirectRuleData $data, ?int $ignoredRuleId): string
    {
        if ($data->targetIsPage || $data->matchType !== RedirectMatchType::Exact || parse_url($targetUrl, PHP_URL_HOST) !== null) {
            return $targetUrl;
        }

        $visitedUrls = [$sourceUrl];
        $currentUrl = $this->comparable($targetUrl);
        $maxDepth = max(1, (int) config('capell-url-manager.redirects.max_chain_depth', 10));

        for ($depth = 0; $depth < $maxDepth; $depth++) {
            if (in_array($currentUrl, $visitedUrls, true)) {
                throw new InvalidArgumentException((string) __('capell-url-manager::validation.redirect_loop'));
            }

            $visitedUrls[] = $currentUrl;

            $nextRule = $this->findActiveExactRule($currentUrl, $data, $ignoredRuleId);

            if (! $nextRule instanceof RedirectRule) {
                return $targetUrl;
            }

            $targetUrl = $nextRule->target_url;

            if (parse_url($targetUrl, PHP_URL_HOST) !== null) {
                return $targetUrl;
            }

            $currentUrl = $this->comparable($targetUrl);
        }

        throw new InvalidArgumentException((string) __('capell-url-manager::validation.redirect_loop'));
    }

    private function findActiveExactRule(string $sourceUrl, RedirectRuleData $data, ?int $ignoredRuleId): ?RedirectRule
    {
        /** @var RedirectRule|null $redirectRule */
        $redirectRule = RedirectRule::query()
            ->when($ignoredRuleId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignoredRuleId))
            ->where('status', RedirectRuleStatus::Active->value)
            ->where('match_type', RedirectMatchType::Exact->value)
            // Gone leads nowhere. The page can come back at that address, so the redirect keeps it.
            ->where('status_code', '!=', 410)
            ->where('target_url', '!=', '')
            ->where('source_hash', $this->hash($sourceUrl))
            ->where(function (Builder $query) use ($data): void {
                $query->whereNull('site_id')
                    ->when($data->siteId !== null, fn (Builder $query): Builder => $query->orWhere('site_id', $data->siteId));
            })
            ->where(function (Builder $query) use ($data): void {
                $query->whereNull('language_id')
                    ->when($data->languageId !== null, fn (Builder $query): Builder => $query->orWhere('language_id', $data->languageId));
            })
            ->first();

        return $redirectRule;
    }

    /**
     * @return list<int>
     */
    private function allowedStatusCodes(): array
    {
        $configuredStatusCodes = config('capell-url-manager.redirects.allowed_status_codes', [301, 302, 307, 308, 410]);

        if (! is_array($configuredStatusCodes)) {
            return [301, 302, 307, 308, 410];
        }

        $statusCodes = [];

        foreach ($configuredStatusCodes as $statusCode) {
            if (is_numeric($statusCode)) {
                $statusCodes[] = (int) $statusCode;
            }
        }

        return $statusCodes === [] ? [301, 302, 307, 308, 410] : array_values(array_unique($statusCodes));
    }

    private function boundedPriority(int $priority): int
    {
        return max(-1000, min(1000, $priority));
    }

    private function hash(string $url): string
    {
        return hash('sha256', $url);
    }
}
