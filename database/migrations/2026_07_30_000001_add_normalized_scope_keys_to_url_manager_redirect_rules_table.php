<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\AuditRedirectRuleScopeKeyMigrationAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string TABLE = 'url_manager_redirect_rules';

    private const string UNIQUE_INDEX = 'url_manager_redirect_rules_unique_normalized_scope';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        $audit = AuditRedirectRuleScopeKeyMigrationAction::run();

        if ($audit->hasConflicts()) {
            throw new RuntimeException(
                'URL Manager normalized scope migration requires manual duplicate repair. '
                . 'No redirect rows were changed or deleted. Resolve every reported group, then rerun the migration. '
                . 'Audit report: '
                . json_encode($audit->reportPayload(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            );
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            if (! Schema::hasColumn(self::TABLE, 'site_scope_key')) {
                $table->unsignedBigInteger('site_scope_key')->default(0)->after('site_id');
            }

            if (! Schema::hasColumn(self::TABLE, 'language_scope_key')) {
                $table->unsignedBigInteger('language_scope_key')->default(0)->after('language_id');
            }
        });

        DB::table(self::TABLE)->update([
            'site_scope_key' => DB::raw('COALESCE(site_id, 0)'),
            'language_scope_key' => DB::raw('COALESCE(language_id, 0)'),
        ]);

        if (! Schema::hasIndex(self::TABLE, self::UNIQUE_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unique(
                    ['site_scope_key', 'language_scope_key', 'source_hash', 'match_type'],
                    self::UNIQUE_INDEX,
                );
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasIndex(self::TABLE, self::UNIQUE_INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropUnique(self::UNIQUE_INDEX);
        });
    }
};
