<?php

declare(strict_types=1);

namespace Capell\UrlManager\Data;

use Spatie\LaravelData\Data;

final class RedirectScopeKeyMigrationAuditData extends Data
{
    /**
     * @param  list<RedirectScopeKeyConflictData>  $conflicts
     */
    public function __construct(
        public readonly array $conflicts,
    ) {}

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    /**
     * @return array{conflicts: list<array{site_scope_key: int, language_scope_key: int, source_hash: string, match_type: string, count: int, redirect_rule_ids: list<int>}>}
     */
    public function reportPayload(): array
    {
        return [
            'conflicts' => array_map(
                static fn (RedirectScopeKeyConflictData $conflict): array => [
                    'site_scope_key' => $conflict->siteScopeKey,
                    'language_scope_key' => $conflict->languageScopeKey,
                    'source_hash' => $conflict->sourceHash,
                    'match_type' => $conflict->matchType,
                    'count' => $conflict->count,
                    'redirect_rule_ids' => $conflict->redirectRuleIds,
                ],
                $this->conflicts,
            ),
        ];
    }
}
