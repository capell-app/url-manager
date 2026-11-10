<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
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
        if (! Schema::hasTable(TableName::resolve(self::TABLE))) {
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

        if (! Schema::hasIndex(TableName::resolve(self::TABLE), TableName::namedIndex('url_manager_redirect_rules', self::UNIQUE_INDEX))) {
            Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
                $table->unique(
                    ['site_scope_key', 'language_scope_key', 'source_hash', 'match_type'],
                    TableName::namedIndex('url_manager_redirect_rules', self::UNIQUE_INDEX),
                );
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(TableName::resolve(self::TABLE)) || ! Schema::hasIndex(TableName::resolve(self::TABLE), TableName::namedIndex('url_manager_redirect_rules', self::UNIQUE_INDEX))) {
            return;
        }

        Schema::table(TableName::resolve(self::TABLE), function (Blueprint $table): void {
            $table->dropUnique(TableName::namedIndex('url_manager_redirect_rules', self::UNIQUE_INDEX));
        });
    }
};
