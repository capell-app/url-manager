<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Support\TableName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use stdClass;

/**
 * Brings referrers stored before the reduction rules existed into line with them.
 *
 * It is idempotent and resumable: rows already in their reduced form are never
 * written, work is done in id-ordered chunks with one short transaction each, and
 * a run that stops can simply be started again. It is safe to run while the site
 * is serving. Run it once more after a rolling deploy, because release code that
 * predates the reduction can still write raw values between the migration and the
 * switch.
 *
 * @method static array{hits: int, opportunities: int} run()
 */
final class ReduceStoredReferrersAction
{
    use AsFake;
    use AsObject;

    public const int ChunkSize = 500;

    private const string HITS = 'url_manager_redirect_hits';

    private const string OPPORTUNITIES = 'url_manager_not_found_opportunities';

    /** @return array{hits: int, opportunities: int} rows changed per table */
    public function handle(): array
    {
        return [
            'hits' => $this->reduceRedirectHits(),
            'opportunities' => $this->reduceOpportunityContexts(),
        ];
    }

    /**
     * A stored header that cannot be reduced to a valid http(s) page is cleared,
     * because that is what recording it today would store.
     */
    public function reduceRedirectHits(): int
    {
        if (! Schema::hasTable(TableName::resolve(self::HITS)) || ! Schema::hasColumn(TableName::resolve(self::HITS), 'referer_url')) {
            return 0;
        }

        $changed = 0;

        DB::table(TableName::resolve(self::HITS))->whereNotNull('referer_url')->chunkById(self::ChunkSize, function (Collection $rows) use (&$changed): void {
            /** @var array<string, list<int|string>> $idsByValue */
            $idsByValue = [];
            /** @var list<int|string> $clearedIds */
            $clearedIds = [];

            foreach ($rows as $row) {
                $reduced = NormalizeReferrerUrlAction::run((string) $row->referer_url);

                if ($reduced === $row->referer_url) {
                    continue;
                }

                if ($reduced === null) {
                    $clearedIds[] = $row->id;
                } else {
                    $idsByValue[$reduced][] = $row->id;
                }
            }

            DB::transaction(function () use ($idsByValue, $clearedIds, &$changed): void {
                if ($clearedIds !== []) {
                    $changed += DB::table(TableName::resolve(self::HITS))->whereIn('id', $clearedIds)->update(['referer_url' => null]);
                }

                foreach ($idsByValue as $value => $ids) {
                    $changed += DB::table(TableName::resolve(self::HITS))->whereIn('id', $ids)->update(['referer_url' => (string) $value]);
                }
            });
        });

        return $changed;
    }

    /**
     * Earlier versions kept the raw Referer header, query string included, in the
     * JSON context. Move a reducible one into the dedicated column unless the
     * column already holds a referrer, and remove the raw header either way, so a
     * value the rules reject is discarded rather than kept.
     *
     * The context is edited as decoded objects so `{}` stays `{}` and `[]` stays
     * `[]`. Rows that hold a raw header are read again under a lock before they are
     * written, so a hit recorded in between is kept and one that arrives meanwhile
     * waits. The stored JSON is never compared with its own text: MySQL never finds
     * such a row and PostgreSQL refuses the query.
     */
    public function reduceOpportunityContexts(): int
    {
        if (! Schema::hasTable(TableName::resolve(self::OPPORTUNITIES)) || ! Schema::hasColumn(TableName::resolve(self::OPPORTUNITIES), 'last_referrer_url')) {
            return 0;
        }

        $changed = 0;

        DB::table(TableName::resolve(self::OPPORTUNITIES))->whereNotNull('context')->select(['id', 'context'])->chunkById(self::ChunkSize, function (Collection $rows) use (&$changed): void {
            $ids = $rows->filter(fn (stdClass $row): bool => $this->contextWithRawReferrer($row) instanceof stdClass)->pluck('id')->all();

            if ($ids !== []) {
                $changed += DB::transaction(fn (): int => $this->reduceLockedOpportunities($ids), 3);
            }
        });

        return $changed;
    }

    /** @param  array<array-key, mixed>  $ids */
    private function reduceLockedOpportunities(array $ids): int
    {
        $changed = 0;
        $rows = DB::table(TableName::resolve(self::OPPORTUNITIES))->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'context', 'last_referrer_url']);

        foreach ($rows as $row) {
            $context = $this->contextWithRawReferrer($row);

            if (! $context instanceof stdClass) {
                continue;
            }

            $raw = $context->referer;
            unset($context->referer);

            $changed += DB::table(TableName::resolve(self::OPPORTUNITIES))->where('id', $row->id)->update([
                'last_referrer_url' => $row->last_referrer_url ?? (is_string($raw) ? NormalizeReferrerUrlAction::run($raw) : null),
                'context' => (array) $context === [] ? null : json_encode($context, JSON_THROW_ON_ERROR),
            ]);
        }

        return $changed;
    }

    private function contextWithRawReferrer(stdClass $row): ?stdClass
    {
        $context = json_decode((string) $row->context, false);

        return $context instanceof stdClass && property_exists($context, 'referer') ? $context : null;
    }
}
