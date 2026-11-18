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

        RecordDeletedPageRedirectAction::run($event->page, $choice['target'] ?? null, $choice['offered'] ?? null);
    }
}
