<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Support\TableName;
use Capell\UrlManager\Data\RedirectScopeKeyConflictData;
use Capell\UrlManager\Data\RedirectScopeKeyMigrationAuditData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use stdClass;
use UnexpectedValueException;

/** @method static RedirectScopeKeyMigrationAuditData run() */
final class AuditRedirectRuleScopeKeyMigrationAction
{
    use AsFake;
    use AsObject;

    private const string TABLE = 'url_manager_redirect_rules';

    public function handle(): RedirectScopeKeyMigrationAuditData
    {
        $groups = DB::table(TableName::resolve(self::TABLE))
            ->selectRaw('COALESCE(site_id, 0) AS site_scope_key')
            ->selectRaw('COALESCE(language_id, 0) AS language_scope_key')
            ->addSelect(['source_hash', 'match_type'])
            ->selectRaw('COUNT(*) AS aggregate_count')
            ->groupByRaw('COALESCE(site_id, 0), COALESCE(language_id, 0), source_hash, match_type')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('site_scope_key')
            ->orderBy('language_scope_key')
            ->orderBy('source_hash')
            ->orderBy('match_type')
            ->get();
        $conflicts = [];

        foreach ($groups as $group) {
            if (! $group instanceof stdClass) {
                continue;
            }

            $siteScopeKey = $this->integerProperty($group, 'site_scope_key');
            $languageScopeKey = $this->integerProperty($group, 'language_scope_key');
            $sourceHash = $this->stringProperty($group, 'source_hash');
            $matchType = $this->stringProperty($group, 'match_type');
            $count = $this->integerProperty($group, 'aggregate_count');
            $redirectRuleIds = $this->conflictingRuleIds(
                $siteScopeKey,
                $languageScopeKey,
                $sourceHash,
                $matchType,
            );

            $conflicts[] = new RedirectScopeKeyConflictData(
                siteScopeKey: $siteScopeKey,
                languageScopeKey: $languageScopeKey,
                sourceHash: $sourceHash,
                matchType: $matchType,
                count: $count,
                redirectRuleIds: $redirectRuleIds,
            );
        }

        return new RedirectScopeKeyMigrationAuditData($conflicts);
    }

    /**
     * @return list<int>
     */
    private function conflictingRuleIds(
        int $siteScopeKey,
        int $languageScopeKey,
        string $sourceHash,
        string $matchType,
    ): array {
        $redirectRuleIds = DB::table(TableName::resolve(self::TABLE))
            ->when(
                $siteScopeKey === 0,
                static fn (Builder $query): Builder => $query->whereNull('site_id'),
                static fn (Builder $query): Builder => $query->where('site_id', $siteScopeKey),
            )
            ->when(
                $languageScopeKey === 0,
                static fn (Builder $query): Builder => $query->whereNull('language_id'),
                static fn (Builder $query): Builder => $query->where('language_id', $languageScopeKey),
            )
            ->where('source_hash', $sourceHash)
            ->where('match_type', $matchType)
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $normalizedRedirectRuleIds = [];

        foreach ($redirectRuleIds as $redirectRuleId) {
            if (is_int($redirectRuleId)) {
                $normalizedRedirectRuleIds[] = $redirectRuleId;

                continue;
            }

            throw_unless(
                is_string($redirectRuleId) && ctype_digit($redirectRuleId),
                UnexpectedValueException::class,
            );
            $normalizedRedirectRuleIds[] = (int) $redirectRuleId;
        }

        return $normalizedRedirectRuleIds;
    }

    private function integerProperty(stdClass $group, string $property): int
    {
        $value = $group->{$property} ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    private function stringProperty(stdClass $group, string $property): string
    {
        $value = $group->{$property} ?? null;

        return is_string($value) ? $value : '';
    }
}
