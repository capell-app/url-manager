<?php

declare(strict_types=1);

namespace Capell\UrlManager\Listeners;

use Capell\Core\Events\PageDeleted;
use Capell\Core\Models\Page;
use Capell\UrlManager\Actions\RecordDeletedPageRedirectAction;
use Capell\UrlManager\Support\DeletedPageRedirectChoice;

final readonly class RecordRedirectForDeletedPage
{
    public function __construct(private DeletedPageRedirectChoice $choices) {}

    public function handle(PageDeleted $event): void
    {
        if (! $event->page instanceof Page) {
            return;
        }

        $choice = $this->choices->pull(DeletedPageRedirectChoice::keyFor($event->page));

        // Nobody chose for a page deleted in code, such as by undoing an import, so a redirect that is there stays.
        RecordDeletedPageRedirectAction::run($event->page, $choice['target'] ?? null, $choice['offered'] ?? null, replaceExisting: $choice !== null);
    }
}
