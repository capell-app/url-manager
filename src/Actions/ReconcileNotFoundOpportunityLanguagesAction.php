<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Support\TableName;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use stdClass;

/**
 * Moves 404 opportunities of a language that is going away onto the "no language"
 * scope. The language foreign key only nulls language_id; it cannot refresh the
 * non-null scope key the unique index relies on, so a deleted language would leave
 * a stale key behind and let a second row for the same URL appear. Moving the rows
 * first, and merging any that now collide with an existing language-less row (hits
 * added together, the converted row kept, or else the ignored one), keeps one row per URL.
 *
 * With a language id the rows of that language are moved (run before it is
 * deleted). Without one, rows already orphaned by a delete that bypassed the model
 * (language_id null, stale key) are repaired. Both run under the capacity lock and
 * re-count the capacity row, because merging removes rows.
 *
 * @method static int run(?int $languageId = null)
 */
final class ReconcileNotFoundOpportunityLanguagesAction
{
    use AsFake;
    use AsObject;

    private const string TABLE = 'url_manager_not_found_opportunities';

    /**
     * @return int the number of rows moved onto the "no language" scope
     */
    public function handle(?int $languageId = null): int
    {
        return DB::transaction(function () use ($languageId): int {
            RecordNotFoundOpportunityAction::lockCapacity();

            $candidates = DB::table(TableName::resolve(self::TABLE))
                ->when(
                    $languageId !== null,
                    static fn ($query) => $query->where('language_id', $languageId),
                    static fn ($query) => $query->whereNull('language_id')->where('language_scope_key', '!=', 0),
                )
                ->lockForUpdate()
                ->get();

            $moved = 0;

            foreach ($candidates->groupBy(static fn (stdClass $row): string => $row->site_scope_key . '|' . $row->source_hash) as $group) {
                $first = $group->first();

                if (! $first instanceof stdClass) {
                    continue;
                }

                $existing = DB::table(TableName::resolve(self::TABLE))
                    ->where('site_scope_key', $first->site_scope_key)
                    ->where('language_scope_key', 0)
                    ->where('source_hash', $first->source_hash)
                    ->whereNotIn('id', $group->pluck('id')->all())
                    ->lockForUpdate()
                    ->get();

                $this->merge($existing->concat($group));
                $moved += $group->count();
            }

            if ($moved > 0) {
                RecordNotFoundOpportunityAction::resyncCapacity();
            }

            return $moved;
        });
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     */
    private function merge(Collection $rows): void
    {
        $ordered = $rows
            ->sortBy([
                static fn (stdClass $first, stdClass $second): int => ($first->redirect_rule_id === null) <=> ($second->redirect_rule_id === null),
                static fn (stdClass $first, stdClass $second): int => ($first->status !== NotFoundOpportunityStatus::Ignored->value) <=> ($second->status !== NotFoundOpportunityStatus::Ignored->value),
                static fn (stdClass $first, stdClass $second): int => (int) $first->id <=> (int) $second->id,
            ])
            ->values();

        $kept = $ordered->first();

        if (! $kept instanceof stdClass) {
            return;
        }

        $others = $ordered->slice(1);
        $newest = $ordered->sortByDesc(static fn (stdClass $row): string => (string) $row->last_seen_at)->values();

        // The unique index is checked per statement, so the rows that would
        // collide with the kept row's new key go first.
        if ($others->isNotEmpty()) {
            DB::table(TableName::resolve(self::TABLE))->whereIn('id', $others->pluck('id')->all())->delete();
        }

        DB::table(TableName::resolve(self::TABLE))->where('id', $kept->id)->update([
            'language_id' => null,
            'language_scope_key' => 0,
            'hit_count' => $ordered->sum(static fn (stdClass $row): int => (int) $row->hit_count),
            'first_seen_at' => $ordered->min('first_seen_at'),
            'last_seen_at' => $ordered->max('last_seen_at'),
            'suggested_target_url' => $newest->pluck('suggested_target_url')->first(static fn (mixed $value): bool => $value !== null),
            'last_referrer_url' => $newest->pluck('last_referrer_url')->first(static fn (mixed $value): bool => $value !== null),
        ]);
    }
}
