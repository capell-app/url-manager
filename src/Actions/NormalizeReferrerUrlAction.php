<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Reduces a Referer header to the page it names: scheme, host, port and path.
 *
 * The path is kept deliberately, because the referring page is the value of the
 * stored column. Credentials, query strings, fragments and `;parameter` (matrix
 * or session id) segments can carry tokens or personal data and are never kept.
 * A path that itself embeds a secret in a plain segment cannot be told apart from
 * a page name and would be kept. Anything that is not valid UTF-8, has no sane
 * host, contains control characters or spaces, or is not an absolute http(s) URL
 * is dropped.
 *
 * @method static string|null run(?string $referrer)
 */
final class NormalizeReferrerUrlAction
{
    use AsFake;
    use AsObject;

    public const int MaximumLength = 2048;

    public function handle(?string $referrer): ?string
    {
        if ($referrer === null) {
            return null;
        }

        $referrer = trim($referrer);

        if ($referrer === '' || ! mb_check_encoding($referrer, 'UTF-8') || preg_match('/[\x00-\x20\x7f<>"\\\\^`{|}]/u', $referrer) === 1) {
            return null;
        }

        $parts = parse_url($referrer);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if (! in_array($scheme, ['http', 'https'], true) || ! $this->isSaneHost($host)) {
            return null;
        }

        $url = $scheme . '://' . $host;

        if (isset($parts['port'])) {
            $url .= ':' . $parts['port'];
        }

        $url .= $this->pathWithoutParameters($parts['path'] ?? '/');

        return mb_strlen($url) > self::MaximumLength ? null : $url;
    }

    private function isSaneHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return preg_match('/^\[[0-9a-f:.]+\]$/', $host) === 1;
        }

        return preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host) === 1;
    }

    private function pathWithoutParameters(string $path): string
    {
        $segments = array_map(
            static fn (string $segment): string => explode(';', $segment, 2)[0],
            explode('/', $path),
        );

        $normalised = implode('/', $segments);

        return $normalised === '' ? '/' : $normalised;
    }
}
