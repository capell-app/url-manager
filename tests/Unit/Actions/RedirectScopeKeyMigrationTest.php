<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\AuditRedirectRuleScopeKeyMigrationAction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('reports legacy nullable-scope duplicates before the additive migration changes schema', function (): void {
    $originalDefaultConnection = config('database.default');
    throw_unless(is_string($originalDefaultConnection), RuntimeException::class);
    Config::set('database.connections.url_manager_upgrade', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    DB::purge('url_manager_upgrade');
    Config::set('database.default', 'url_manager_upgrade');

    try {
        Schema::create('url_manager_redirect_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->unsignedBigInteger('language_id')->nullable();
            $table->char('source_hash', 64);
            $table->string('match_type');
            $table->unique(
                ['site_id', 'language_id', 'source_hash', 'match_type'],
                'url_manager_redirect_rules_unique_source',
            );
        });
        $sourceHash = hash('sha256', '/legacy-duplicate');

        DB::table('url_manager_redirect_rules')->insert([
            [
                'site_id' => null,
                'language_id' => null,
                'source_hash' => $sourceHash,
                'match_type' => 'exact',
            ],
            [
                'site_id' => null,
                'language_id' => null,
                'source_hash' => $sourceHash,
                'match_type' => 'exact',
            ],
        ]);

        $audit = AuditRedirectRuleScopeKeyMigrationAction::run();
        $migration = require __DIR__ . '/../../../database/migrations/2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table.php';

        expect($audit->hasConflicts())->toBeTrue()
            ->and($audit->conflicts)->toHaveCount(1)
            ->and($audit->conflicts[0]->siteScopeKey)->toBe(0)
            ->and($audit->conflicts[0]->languageScopeKey)->toBe(0)
            ->and($audit->conflicts[0]->count)->toBe(2)
            ->and($audit->conflicts[0]->redirectRuleIds)->toBe([1, 2])
            ->and(fn (): mixed => $migration->up())
            ->toThrow(RuntimeException::class, 'No redirect rows were changed or deleted.')
            ->and(Schema::hasColumn('url_manager_redirect_rules', 'site_scope_key'))->toBeFalse()
            ->and(Schema::hasColumn('url_manager_redirect_rules', 'language_scope_key'))->toBeFalse()
            ->and(DB::table('url_manager_redirect_rules')->count())->toBe(2);
    } finally {
        Schema::dropIfExists('url_manager_redirect_rules');
        DB::purge('url_manager_upgrade');
        Config::set('database.default', $originalDefaultConnection);
    }
});
