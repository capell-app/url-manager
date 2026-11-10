<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the 404 opportunity bound a database guarantee.
 *
 * - Non-null scope keys (0 stands for "no site" / "no language") join a unique
 *   index with the source hash, so the database itself refuses a second row for
 *   the same URL and scope; the original unique index could not, because NULL
 *   never collides.
 * - A single capacity counter row is claimed with a conditional UPDATE in the
 *   same transaction as the insert, so concurrent misses can never push the
 *   table past its configured size.
 *
 * Existing duplicates (only possible for site-less or language-less rows) are
 * merged into one row first, keeping the converted row when there is one and
 * adding their hit counts together.
 */
return new class extends Migration
{
    private const string TABLE = 'url_manager_not_found_opportunities';

    private const string CAPACITY_TABLE = 'url_manager_not_found_capacity';

    private const string UNIQUE_INDEX = 'url_manager_not_found_unique_scope_source';

    public function up(): void
    {
        if (! Schema::hasTable(TableName::resolve(self::TABLE))) {
            return;
        }

        // Refuse a foreign table occupying the capacity name before any opportunity data changes.
        $capacityExists = TableName::existsAndIsOwned(self::CAPACITY_TABLE, basename(__FILE__, '.php'));

        Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
            if (! Schema::hasColumn(TableName::resolve(self::TABLE), 'site_scope_key')) {
                $table->unsignedBigInteger('site_scope_key')->default(0)->after('site_id');
            }

            if (! Schema::hasColumn(TableName::resolve(self::TABLE), 'language_scope_key')) {
                $table->unsignedBigInteger('language_scope_key')->default(0)->after('language_id');
            }
        });

        DB::table(TableName::resolve(self::TABLE))->update([
            'site_scope_key' => DB::raw('COALESCE(site_id, 0)'),
            'language_scope_key' => DB::raw('COALESCE(language_id, 0)'),
        ]);

        $this->mergeDuplicates();

        if (! Schema::hasIndex(TableName::resolve(self::TABLE), TableName::namedIndex(self::TABLE, self::UNIQUE_INDEX))) {
            Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
                $table->unique(['site_scope_key', 'language_scope_key', 'source_hash'], TableName::namedIndex(self::TABLE, self::UNIQUE_INDEX));
            });
        }

        if (! $capacityExists) {
            Schema::create(TableName::resolve('url_manager_not_found_capacity'), function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->unsignedBigInteger('tracked')->default(0);
            });
        }

        DB::table(TableName::resolve(self::CAPACITY_TABLE))->updateOrInsert(['id' => 1], ['tracked' => DB::table(TableName::resolve(self::TABLE))->count()]);
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve(self::CAPACITY_TABLE));

        if (! Schema::hasTable(TableName::resolve(self::TABLE))) {
            return;
        }

        if (Schema::hasIndex(TableName::resolve(self::TABLE), TableName::namedIndex(self::TABLE, self::UNIQUE_INDEX))) {
            Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
                $table->dropUnique(TableName::namedIndex(self::TABLE, self::UNIQUE_INDEX));
            });
        }

        Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
            foreach (['site_scope_key', 'language_scope_key'] as $column) {
                if (Schema::hasColumn(TableName::resolve(self::TABLE), $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function mergeDuplicates(): void
    {
        $groups = DB::table(TableName::resolve(self::TABLE))
            ->select(['site_scope_key', 'language_scope_key', 'source_hash'])
            ->groupBy(['site_scope_key', 'language_scope_key', 'source_hash'])
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            DB::transaction(function () use ($group): void {
                $rows = DB::table(TableName::resolve(self::TABLE))
                    ->where('site_scope_key', $group->site_scope_key)
                    ->where('language_scope_key', $group->language_scope_key)
                    ->where('source_hash', $group->source_hash)
                    ->orderByRaw('CASE WHEN redirect_rule_id IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $kept = $rows->first();

                if ($kept === null) {
                    return;
                }

                DB::table(TableName::resolve(self::TABLE))->where('id', $kept->id)->update([
                    'hit_count' => $rows->sum(static fn (object $row): int => (int) $row->hit_count),
                    'first_seen_at' => $rows->min('first_seen_at'),
                    'last_seen_at' => $rows->max('last_seen_at'),
                ]);

                DB::table(TableName::resolve(self::TABLE))->whereIn('id', $rows->skip(1)->pluck('id')->all())->delete();
            });
        }
    }
};
