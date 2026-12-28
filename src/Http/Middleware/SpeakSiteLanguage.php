<?php

declare(strict_types=1);

namespace Capell\UrlManager\Http\Middleware;

use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\Frontend\Support\Loader\SiteResolver;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Draws the pages this package has at addresses of its own in the language of the site that answers there. No CMS page
 * stands at such an address, so nothing else sets it, and the page would be in the language of the installation.
 *
 * Each package with public addresses has its own copy, because no package may need another one to be on disk.
 */
final readonly class SpeakSiteLanguage
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->locale($request);

        if ($locale === null) {
            return $next($request);
        }

        $scope = resolve(FrontendLocaleScope::class);
        $scope->apply($locale);

        try {
            return $next($request);
        } finally {
            $scope->restore();
        }
    }

    /** Null where no site answers, and without Capell's public pages. */
    private function locale(Request $request): ?string
    {
        if (! class_exists(SiteResolver::class) || ! app()->bound(FrontendLocaleScope::class)) {
            return null;
        }

        try {
            [, $language] = SiteResolver::resolve($request->fullUrl(), SiteLoader::getSites());
        } catch (Throwable) {
            // The page is worth more to the visitor in another language than not at all.
            return null;
        }

        return filled($language->locale) ? (string) $language->locale : (string) $language->code;
    }
}
