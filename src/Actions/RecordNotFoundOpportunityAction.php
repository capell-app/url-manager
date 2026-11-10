<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Support\TableName;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Exceptions\NotFoundOpportunityCapacityReachedException;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JsonException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Counts a missed URL without a read-modify-write: repeat misses are one atomic
 * UPDATE. A new URL is admitted in one transaction that claims a slot on the
 * capacity counter row (an UPDATE that only succeeds while the counter is below
 * the configured limit) and inserts the row; the database serialises concurrent
 * claims on that row, so concurrent misses can never push the table past its
 * limit. The (site, language, source) scope keys are non-null and unique, so the
 * database itself refuses a second row for the same URL; the losing request rolls
 * its claim back and counts against the winner's row instead.
 *
 * Once the limit is reached a new URL raises
 * NotFoundOpportunityCapacityReachedException while existing ones keep counting,
 * so scanner traffic cannot grow the table without bound. A database failure
 * rolls the whole admission back, so nothing is recorded.
 *
 * @method static NotFoundOpportunity run(NotFoundOpportunityData $data)
 */
final class RecordNotFoundOpportunityAction
{
    use AsFake;
    use AsObject;

    public const string CAPACITY_TABLE = 'url_manager_not_found_capacity';

    private const int DEFAULT_MAX_TRACKED_URLS = 10000;

    private const int CAPACITY_ROW = 1;

    public static function limit(): int
    {
        $configured = config('capell-url-manager.not_found.max_tracked_urls', self::DEFAULT_MAX_TRACKED_URLS);

        return max(1, is_numeric($configured) ? (int) $configured : self::DEFAULT_MAX_TRACKED_URLS);
    }

    /**
     * Re-counts the tracked URLs onto the capacity row. Callers that delete
     * opportunities run this in the same transaction as the delete, after locking
     * the row, so a concurrent admission cannot slip between the two.
     */
    public static function resyncCapacity(): void
    {
        // A locking read is a current read: under REPEATABLE READ a plain count inside an
        // ambient transaction would use the snapshot taken at that transaction's first read
        // and miss rows committed (or removed) since, writing a stale total onto the counter.
        $tracked = NotFoundOpportunity::query()->sharedLock()->count();

        $updated = DB::table(TableName::resolve(self::CAPACITY_TABLE))->where('id', self::CAPACITY_ROW)->update(['tracked' => $tracked]);

        if ($updated === 0) {
            DB::table(TableName::resolve(self::CAPACITY_TABLE))->insertOrIgnore(['id' => self::CAPACITY_ROW, 'tracked' => $tracked]);
        }
    }

    public static function lockCapacity(): void
    {
        DB::table(TableName::resolve(self::CAPACITY_TABLE))->where('id', self::CAPACITY_ROW)->lockForUpdate()->first();
    }

    public function handle(NotFoundOpportunityData $data): NotFoundOpportunity
    {
        $sourceUrl = NormalizeManagedUrlAction::run($data->sourceUrl);
        $sourceHash = hash('sha256', $sourceUrl);
        $referrerUrl = NormalizeReferrerUrlAction::run($data->referrerUrl);
        $now = now();

        $existing = $this->countExisting($data, $sourceHash, $sourceUrl, $referrerUrl, $now);

        if ($existing instanceof NotFoundOpportunity) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($data, $sourceHash, $sourceUrl, $referrerUrl, $now): NotFoundOpportunity {
                $this->claimCapacity();

                return NotFoundOpportunity::query()->create([
                    'site_id' => $data->siteId,
                    'language_id' => $data->languageId,
                    'source_hash' => $sourceHash,
                    'source_url' => $sourceUrl,
                    'hit_count' => $data->countsAsHit ? 1 : 0,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'suggested_target_url' => $data->suggestedTargetUrl,
                    'last_referrer_url' => $referrerUrl,
                    'status' => $data->status,
                    'context' => $data->context,
                ]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Another request admitted the same URL first; its claim stands and
            // this one was rolled back with the failed insert.
            $winner = $this->countExisting($data, $sourceHash, $sourceUrl, $referrerUrl, $now);

            if ($winner instanceof NotFoundOpportunity) {
                return $winner;
            }

            throw $exception;
        }
    }

    private function countExisting(
        NotFoundOpportunityData $data,
        string $sourceHash,
        string $sourceUrl,
        ?string $referrerUrl,
        CarbonInterface $now,
    ): ?NotFoundOpportunity {
        if ($data->countsAsHit && $this->incrementExisting($data, $sourceHash, $sourceUrl, $referrerUrl, $now) === 0) {
            return null;
        }

        return $this->scoped($data, $sourceHash)->first();
    }

    /**
     * @throws NotFoundOpportunityCapacityReachedException
     */
    private function claimCapacity(): void
    {
        $limit = self::limit();

        $claimed = DB::table(TableName::resolve(self::CAPACITY_TABLE))
            ->where('id', self::CAPACITY_ROW)
            ->where('tracked', '<', $limit)
            ->increment('tracked');

        if ($claimed === 1) {
            return;
        }

        // A full counter may be overstated: opportunities removed by a cascading
        // delete (a site) or an install that predates the counter never gave their
        // slots back. Re-count under the capacity lock before refusing, so one
        // site's removal cannot block every other site until pruning runs.
        self::lockCapacity();
        self::resyncCapacity();

        $claimed = DB::table(TableName::resolve(self::CAPACITY_TABLE))
            ->where('id', self::CAPACITY_ROW)
            ->where('tracked', '<', $limit)
            ->increment('tracked');

        if ($claimed === 1) {
            return;
        }

        throw NotFoundOpportunityCapacityReachedException::forLimit($limit);
    }

    /**
     * @throws JsonException
     */
    private function incrementExisting(
        NotFoundOpportunityData $data,
        string $sourceHash,
        string $sourceUrl,
        ?string $referrerUrl,
        CarbonInterface $now,
    ): int {
        $extra = [
            'source_url' => $sourceUrl,
            'last_seen_at' => $now,
            'context' => $data->context === null ? null : json_encode($data->context, JSON_THROW_ON_ERROR),
        ];

        // A direct visit must not erase the last known referring page, and a plain
        // miss must not erase a suggestion the suggestion builder already found.
        if ($referrerUrl !== null) {
            $extra['last_referrer_url'] = $referrerUrl;
        }

        if ($data->suggestedTargetUrl !== null) {
            $extra['suggested_target_url'] = $data->suggestedTargetUrl;
        }

        return $this->scoped($data, $sourceHash)->increment('hit_count', 1, $extra);
    }

    /**
     * @return Builder<NotFoundOpportunity>
     */
    private function scoped(NotFoundOpportunityData $data, string $sourceHash): Builder
    {
        return NotFoundOpportunity::query()
            ->where('site_scope_key', $data->siteId ?? 0)
            ->where('language_scope_key', $data->languageId ?? 0)
            ->where('source_hash', $sourceHash);
    }
}
