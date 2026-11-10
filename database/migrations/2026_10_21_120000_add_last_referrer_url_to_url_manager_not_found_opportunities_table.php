<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Capell\UrlManager\Actions\ReduceStoredReferrersAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string TABLE = 'url_manager_not_found_opportunities';

    public function up(): void
    {
        if (! Schema::hasTable(TableName::resolve(self::TABLE))) {
            return;
        }

        if (! Schema::hasColumn(TableName::resolve(self::TABLE), 'last_referrer_url')) {
            Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
                $table->string('last_referrer_url', 2048)->nullable()->after('suggested_target_url');
            });
        }

        // Earlier versions kept the raw Referer header, query string included, in the
        // JSON context. Move the referring page into the new column and discard the raw
        // header, including values the reduction rules reject.
        resolve(ReduceStoredReferrersAction::class)->reduceOpportunityContexts();
    }

    /**
     * Drops the column only. The raw Referer headers that up() moved out of the
     * JSON context are not restored: they carried query strings and were the data
     * this change stopped storing, so rolling back loses the referring pages.
     */
    public function down(): void
    {
        if (Schema::hasTable(TableName::resolve(self::TABLE)) && Schema::hasColumn(TableName::resolve(self::TABLE), 'last_referrer_url')) {
            Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
                $table->dropColumn('last_referrer_url');
            });
        }
    }
};
