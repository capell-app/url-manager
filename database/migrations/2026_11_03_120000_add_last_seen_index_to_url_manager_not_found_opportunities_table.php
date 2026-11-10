<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string TABLE = 'url_manager_not_found_opportunities';

    private const string INDEX = 'url_manager_not_found_last_seen_idx';

    public function up(): void
    {
        if (! Schema::hasTable(TableName::resolve(self::TABLE)) || Schema::hasIndex(TableName::resolve(self::TABLE), TableName::namedIndex(self::TABLE, self::INDEX))) {
            return;
        }

        // Retention pruning deletes by last_seen_at; without an index it scans the table.
        Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
            $table->index('last_seen_at', TableName::namedIndex(self::TABLE, self::INDEX));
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
