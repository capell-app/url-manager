<?php

declare(strict_types=1);

namespace Capell\UrlManager\Support;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Http\Request;

/**
 * The site, the language and the address of a visit, as Capell's public pages found them. The address is the one
 * within the site: for a site at example.com/de it is without the /de, as in every redirect.
 */
final readonly class VisitedAddress
{
    private function __construct(
        public string $url,
        public ?int $siteId,
        public ?int $languageId,
    ) {}

    /** Asked once the page was looked for: before that, nobody knows the site. */
    public static function from(Request $request): self
    {
        $site = $request->attributes->get('site');
        $language = $request->attributes->get('language');

        if ($site instanceof Site) {
            return new self($request->getRequestUri(), self::key($site), $language instanceof Language ? self::key($language) : null);
        }

        if (! class_exists(FrontendState::class) || ! app()->bound(FrontendState::class)) {
            return new self($request->getRequestUri(), null, null);
        }

        $visit = resolve(FrontendState::class);
        $site = $visit->site();
        $language = $visit->language();

        if (! $site instanceof Site) {
            return new self($request->getRequestUri(), null, null);
        }

        return new self(
            $visit->relativePath() ?? $request->getRequestUri(),
            self::key($site),
            $language instanceof Language ? self::key($language) : null,
        );
    }

    private static function key(Site|Language $model): ?int
    {
        $key = $model->getKey();

        return is_numeric($key) ? (int) $key : null;
    }
}
