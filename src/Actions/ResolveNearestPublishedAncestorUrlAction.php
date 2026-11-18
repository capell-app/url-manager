<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Enums\PublishStatusEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The address of the closest published ancestor of a page in a language: the
 * natural place to send visitors once the page itself is gone.
 *
 * @method static string|null run(Page $page, int $languageId)
 */
final class ResolveNearestPublishedAncestorUrlAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page, int $languageId): ?string
    {
        foreach ($page->ancestors()->get()->reverse() as $ancestor) {
            if (! $ancestor instanceof Page || $ancestor->trashed() || PublishStatusEnum::fromModel($ancestor) !== PublishStatusEnum::published) {
                continue;
            }

            $url = PageUrl::query()
                ->where('pageable_type', $ancestor->getMorphClass())
                ->where('pageable_id', $ancestor->getKey())
                ->where('language_id', $languageId)
                ->where('status', true)
                ->where(fn ($query) => $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect->value))
                ->value('url');

            if (is_string($url) && $url !== '') {
                return NormalizeManagedUrlAction::run($url);
            }
        }

        return null;
    }
}
