<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string TABLE = 'url_manager_redirect_rules';

    private const string INDEX = 'url_manager_redirect_rules_source_lookup_idx';

    public function up(): void
    {
        if (! Schema::hasTable(TableName::resolve(self::TABLE)) || Schema::hasIndex(TableName::resolve(self::TABLE), TableName::namedIndex(self::TABLE, self::INDEX))) {
            return;
        }

        // Every request that is not a page looks a rule up by source hash. The unique index leads with the site and
        // language scope, which the lookup does not constrain to one value, so it cannot narrow by hash first.
        Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
            $table->index(['source_hash', 'match_type', 'status'], TableName::namedIndex(self::TABLE, self::INDEX));
        });
    }

    public function down(): void
    {
        if (Schema::hasTable(TableName::resolve(self::TABLE)) && Schema::hasIndex(TableName::resolve(self::TABLE), TableName::namedIndex(self::TABLE, self::INDEX))) {
            Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
                $table->dropIndex(TableName::namedIndex(self::TABLE, self::INDEX));
            });
        }
    }
};
