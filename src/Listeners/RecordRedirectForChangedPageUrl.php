<?php

declare(strict_types=1);

namespace Capell\UrlManager\Listeners;

use Capell\Core\Events\PageUrlChanged;
use Capell\UrlManager\Actions\RecordChangedUrlRedirectAction;
use Capell\UrlManager\Data\ChangedUrlRedirectData;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Throwable;

final class RecordRedirectForChangedPageUrl implements ShouldHandleEventsAfterCommit
{
    /** The page is saved by now, so a redirect that cannot be made is reported and never shown as a failed save. */
    public function handle(PageUrlChanged $event): void
    {
        try {
            RecordChangedUrlRedirectAction::run(new ChangedUrlRedirectData(
                previousUrl: $event->old_url,
                currentUrl: $event->new_url,
                siteId: $event->site_id,
                languageId: $event->language_id,
                notes: __('capell-url-manager::generic.changed_url_redirect_note'),
            ));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
