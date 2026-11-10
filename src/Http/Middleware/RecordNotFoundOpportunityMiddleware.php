<?php

declare(strict_types=1);

namespace Capell\UrlManager\Http\Middleware;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Exceptions\NotFoundOpportunityCapacityReachedException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RecordNotFoundOpportunityMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND || ! (bool) config('capell-url-manager.not_found.capture_middleware_enabled', true)) {
            return $response;
        }

        $path = '/' . ltrim($request->path(), '/');

        if ($this->isIgnoredPath($path)) {
            return $response;
        }

        // Recording is bookkeeping: a cache or persistence failure, including the
        // rate limiter's cache, must never replace the visitor's 404 response
        // with an error page.
        try {
            if ($this->clientExceededRecordingBudget($request)) {
                return $response;
            }

            RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
                sourceUrl: $request->getRequestUri(),
                siteId: $this->modelKey($request->attributes->get('site')),
                languageId: $this->modelKey($request->attributes->get('language')),
                context: [
                    'source' => 'frontend_404_middleware',
                ],
                referrerUrl: $request->headers->get('referer'),
            ));
        } catch (NotFoundOpportunityCapacityReachedException) {
            // Expected once the table is full; existing URLs still count.
        } catch (Throwable $exception) {
            // A database failure rolls the admission back, so nothing is recorded;
            // the visitor still gets the ordinary 404.
            report($exception);
        }

        return $response;
    }

    /**
     * A scanner walking thousands of paths from one address would otherwise write
     * one row per probe. The visitor still gets the 404; only the bookkeeping stops.
     * The limiter key is a hash, so no client address is stored.
     */
    private function clientExceededRecordingBudget(Request $request): bool
    {
        $configured = config('capell-url-manager.not_found.max_recordings_per_client_per_minute', 30);
        $limit = max(1, is_numeric($configured) ? (int) $configured : 30);
        $key = 'capell-url-manager:not-found-client:' . hash('sha256', (string) $request->ip());

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }

    private function isIgnoredPath(string $path): bool
    {
        $ignoredPrefixes = config('capell-url-manager.not_found.ignored_path_prefixes', []);

        if (! is_array($ignoredPrefixes)) {
            return false;
        }

        foreach ($ignoredPrefixes as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function modelKey(mixed $value): ?int
    {
        if ($value instanceof Site || $value instanceof Language) {
            return (int) $value->getKey();
        }

        return null;
    }
}
