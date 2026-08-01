<?php

declare(strict_types=1);

namespace Capell\UrlManager\Data;

use Spatie\LaravelData\Data;

final class RedirectScopeKeyConflictData extends Data
{
    /**
     * @param  list<int>  $redirectRuleIds
     */
    public function __construct(
        public readonly int $siteScopeKey,
        public readonly int $languageScopeKey,
        public readonly string $sourceHash,
        public readonly string $matchType,
        public readonly int $count,
        public readonly array $redirectRuleIds,
    ) {}
}
