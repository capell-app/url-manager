<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\UrlManager\Data\RedirectRuleData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * A deleted page's addresses stop being a silent 404: each answers 301 to the
 * target the editor chose, or 410 Gone when they chose none. A failure here is
 * reported, never allowed to undo the deletion that already happened.
 *
 * @method static int run(Page $page, ?string $target = null, ?string $offered = null)
 */
final class RecordDeletedPageRedirectAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  string|null  $target  What the editor chose; null or empty means no redirect.
     * @param  string|null  $offered  The prefilled suggestion. When the editor kept it, each language
     *                                uses its own nearest published ancestor instead.
     * @return int The number of rules recorded.
     */
    public function handle(Page $page, ?string $target = null, ?string $offered = null): int
    {
        $target = $this->clean($target);
        $recorded = 0;

        $urls = PageUrl::withTrashed()
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())
            ->where(fn ($query) => $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect->value))
            ->get();

        foreach ($urls as $pageUrl) {
            $source = NormalizeManagedUrlAction::run($pageUrl->url);

            if ($source === '' || $source === '/') {
                continue;
            }

            $languageId = is_numeric($pageUrl->language_id) ? (int) $pageUrl->language_id : null;
            $destination = $target !== null && $target === $offered && $languageId !== null
                ? (ResolveNearestPublishedAncestorUrlAction::run($page, $languageId) ?? $target)
                : $target;

            if ($destination !== null && NormalizeManagedUrlAction::run($destination) === $source) {
                continue;
            }

            try {
                UpsertRedirectRuleAction::run(new RedirectRuleData(
                    sourceUrl: $source,
                    targetUrl: $destination ?? '',
                    siteId: is_numeric($pageUrl->site_id) ? (int) $pageUrl->site_id : null,
                    languageId: $languageId,
                    statusCode: $destination === null ? 410 : 301,
                    notes: (string) __('capell-url-manager::generic.deleted_page_redirect_note'),
                ));
                $recorded++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $recorded;
    }

    private function clean(?string $target): ?string
    {
        $target = trim((string) $target);

        return $target === '' ? null : $target;
    }
}
