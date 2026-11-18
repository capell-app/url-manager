<?php

declare(strict_types=1);

namespace Capell\UrlManager\Support;

use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\UrlManager\Actions\ResolveNearestPublishedAncestorUrlAction;

/**
 * The redirect target the delete dialog offers: the nearest published
 * ancestor's address, taken in the language of the page's first address.
 */
final class DeletedPageRedirectOffer
{
    public static function for(Page $page): ?string
    {
        $languageId = PageUrl::query()
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())
            ->where(fn ($query) => $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect->value))
            ->orderBy('id')
            ->value('language_id');

        return is_numeric($languageId) ? ResolveNearestPublishedAncestorUrlAction::run($page, (int) $languageId) : null;
    }
}
