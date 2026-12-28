<?php

declare(strict_types=1);

namespace Capell\UrlManager\Http\Middleware;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Data\RedirectResolutionData;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ServeGoneRedirectRuleMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND) {
            return $response;
        }

        $resolution = ResolveRedirectRuleAction::run(
            requestUrl: $request->getRequestUri(),
            siteId: $this->modelKey($request->attributes->get('site')),
            languageId: $this->modelKey($request->attributes->get('language')),
            refererUrl: $request->headers->get('referer'),
            userAgent: $request->userAgent(),
            ipAddress: $request->ip(),
            statusCode: Response::HTTP_GONE,
        );

        if ($resolution instanceof RedirectResolutionData && $resolution->statusCode === Response::HTTP_GONE) {
            // The page's own middleware has put the language of the installation back by now.
            return new SpeakSiteLanguage()->handle(
                $request,
                static fn (): Response => response()->view('capell-url-manager::public.gone', [], Response::HTTP_GONE),
            );
        }

        return $response;
    }

    private function modelKey(mixed $value): ?int
    {
        if ($value instanceof Site || $value instanceof Language) {
            $key = $value->getKey();

            if (is_int($key)) {
                return $key;
            }

            if (is_string($key) && ctype_digit($key)) {
                return (int) $key;
            }
        }

        return null;
    }
}
