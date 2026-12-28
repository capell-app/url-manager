<?php

declare(strict_types=1);

namespace Capell\UrlManager\Support;

use Capell\Core\Models\Page;

/**
 * What the editor chose in the delete dialog, held for the request so the
 * page-deleted listener can act on it. A page deleted any other way has no
 * choice and is answered with 410 Gone, unless a rule for its address is there.
 */
final class DeletedPageRedirectChoice
{
    /** @var array<string, array{target: string|null, offered: string|null}> */
    private array $choices = [];

    public static function keyFor(Page $page): string
    {
        $key = $page->getKey();

        return is_int($key) || is_string($key) ? (string) $key : '';
    }

    public function remember(string $pageKey, ?string $target, ?string $offered): void
    {
        $this->choices[$pageKey] = ['target' => $target, 'offered' => $offered];
    }

    /**
     * @return array{target: string|null, offered: string|null}|null
     */
    public function pull(string $pageKey): ?array
    {
        $choice = $this->choices[$pageKey] ?? null;
        unset($this->choices[$pageKey]);

        return $choice;
    }
}
