<?php

declare(strict_types=1);

namespace Capell\UrlManager\Support\Redirects;

use Capell\Core\Models\SiteDomain;
use Illuminate\Database\QueryException;

/**
 * Shared allowlist check for absolute redirect target hosts.
 *
 * Used both at save time (validating the literal rule template) and at runtime
 * (validating the host of the URL actually produced after regex backreference
 * substitution). The runtime check is the defence-in-depth point: a regex rule
 * may store a template such as "https://$1.example.org/" whose literal host
 * ("$1.example.org") differs from the host produced once the backreference is
 * substituted at request time.
 */
final class RedirectTargetHostGuard
{
    /**
     * Determine whether the given target URL is safe to redirect to.
     *
     * A single-slash relative path stays on the current origin and is allowed.
     * Browsers treat a leading "//", a backslash anywhere in the authority and
     * control characters as a scheme-relative jump to another host, so any
     * target containing a backslash or control character, or beginning with
     * two or more slashes, is refused. As defence in depth, a local target is
     * also checked for an authority-like prefix after one percent decode.
     * Absolute targets must use http(s) and
     * name the application host, a configured allowlisted host or a domain
     * the install serves through a SiteDomain.
     */
    public static function isAllowedTargetUrl(string $targetUrl): bool
    {
        // An empty target carries no Location (Gone rules store none).
        if ($targetUrl === '') {
            return true;
        }

        if ($targetUrl !== trim($targetUrl)) {
            return false;
        }

        if (str_contains($targetUrl, '\\') || preg_match('/[\x00-\x1F\x7F]/', $targetUrl) === 1) {
            return false;
        }

        if (str_starts_with($targetUrl, '/')) {
            $decoded = rawurldecode($targetUrl);

            return preg_match('/^\/[\/\\\\\x00-\x1F\x7F]/', $decoded) !== 1;
        }

        $parts = parse_url($targetUrl);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            return false;
        }

        if (! is_string($host) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower($host);

        return in_array($host, self::allowedAbsoluteTargetHosts(), true)
            || in_array($host, self::siteDomainHosts(), true);
    }

    /**
     * @return list<string>
     */
    public static function siteDomainHosts(): array
    {
        try {
            $domains = SiteDomain::query()
                ->whereNotNull('domain')
                ->where('domain', '!=', '')
                ->pluck('domain')
                ->all();
        } catch (QueryException) {
            return [];
        }

        $hosts = [];

        foreach ($domains as $domain) {
            if (! is_string($domain) || trim($domain) === '') {
                continue;
            }

            $domain = strtolower(trim($domain));
            $host = str_contains($domain, '://') ? parse_url($domain, PHP_URL_HOST) : parse_url('https://' . $domain, PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * @return list<string>
     */
    public static function allowedAbsoluteTargetHosts(): array
    {
        $configuredHosts = [];
        $configuredHostValues = config('capell-url-manager.redirects.absolute_target_allowed_hosts', []);

        if (is_array($configuredHostValues)) {
            foreach ($configuredHostValues as $configuredHost) {
                if (is_string($configuredHost) && trim($configuredHost) !== '') {
                    $configuredHosts[] = strtolower(trim($configuredHost));
                }
            }
        }

        if ((bool) config('capell-url-manager.redirects.allow_app_url_host', true)) {
            $appUrl = config('app.url');
            $appHost = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;

            if (is_string($appHost) && $appHost !== '') {
                $configuredHosts[] = strtolower($appHost);
            }
        }

        return array_values(array_unique($configuredHosts));
    }
}
