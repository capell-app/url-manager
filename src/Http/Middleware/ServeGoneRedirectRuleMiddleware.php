<?php

declare(strict_types=1);

namespace Capell\UrlManager\Http\Middleware;

use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Data\RedirectResolutionData;
use Capell\UrlManager\Support\VisitedAddress;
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

        $visited = VisitedAddress::from($request);
        $resolution = ResolveRedirectRuleAction::run(
            requestUrl: $visited->url,
            siteId: $visited->siteId,
            languageId: $visited->languageId,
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
}
