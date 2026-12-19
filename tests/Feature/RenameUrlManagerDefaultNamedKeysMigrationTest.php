<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Capell\Tests\Support\RequestedServerDatabase;
use Capell\Tests\Support\TimestampColumnScenario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

function runUrlManagerKeyRenameMigration(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_12_000002_rename_url_manager_default_named_keys.php';
    $migration->up();
}

/** Tables as an install created before the keys were named explicitly holds them, or as a fresh install gets them. */
function createUrlManagerKeyTables(bool $fresh): void
{
    config(['capell.database.table_prefix' => TimestampColumnScenario::PREFIX]);
    $rules = TableName::resolve('url_manager_redirect_rules');
    $opportunities = TableName::resolve('url_manager_not_found_opportunities');
    dropUrlManagerKeyTables();

    Schema::create($rules, static function (Blueprint $table) use ($fresh): void {
        $table->id();
        $table->unsignedBigInteger('site_id')->nullable();
        $table->unsignedBigInteger('language_id')->nullable();
        $table->string('status', 20);
        $fresh
            ? $table->index(['site_id', 'language_id', 'status'], TableName::namedIndex('url_manager_redirect_rules', 'url_manager_redirect_rules_site_language_status_index'))
            : $table->index(['site_id', 'language_id', 'status']);
    });
    Schema::create($opportunities, static function (Blueprint $table) use ($rules, $fresh): void {
        $table->id();
        $fresh
            ? $table->foreignId('redirect_rule_id')->nullable()->constrained($rules, indexName: TableName::namedIndex('url_manager_not_found_opportunities', 'url_manager_not_found_opportunities_redirect_rule_fk'))->nullOnDelete()
            : $table->foreignId('redirect_rule_id')->nullable()->constrained($rules)->nullOnDelete();
    });
}

function dropUrlManagerKeyTables(): void
{
    config(['capell.database.table_prefix' => TimestampColumnScenario::PREFIX]);
    Schema::dropIfExists(TableName::resolve('url_manager_not_found_opportunities'));
    Schema::dropIfExists(TableName::resolve('url_manager_redirect_rules'));
}

/** @return array{rules: list<string>, opportunities: list<string>, foreign: list<string>} sorted key names */
function urlManagerKeyNames(): array
{
    $names = static function (array $rows): array {
        // SQLite reports its foreign keys without names, so only named keys are listed.
        $found = array_values(array_filter(array_column($rows, 'name'), is_string(...)));
        sort($found);

        return $found;
    };
    $opportunities = TableName::resolve('url_manager_not_found_opportunities');

    return [
        'rules' => $names(Schema::getIndexes(TableName::resolve('url_manager_redirect_rules'))),
        'opportunities' => $names(Schema::getIndexes($opportunities)),
        'foreign' => $names(Schema::getForeignKeys($opportunities)),
    ];
}

afterEach(function (): void {
    RequestedServerDatabase::restore(dropUrlManagerKeyTables(...));
});

it('gives an install holding Laravel-derived key names the names a fresh install gets, once', function (): void {
    $driver = RequestedServerDatabase::use();
    createUrlManagerKeyTables(fresh: false);
    $prefix = TimestampColumnScenario::PREFIX;

    runUrlManagerKeyRenameMigration();
    $renamed = urlManagerKeyNames();
    runUrlManagerKeyRenameMigration();

    expect($renamed['rules'])->toContain($prefix . 'url_manager_redirect_rules_site_language_status_index')
        ->not->toContain($prefix . 'url_manager_redirect_rules_site_id_language_id_status_index')
        ->and($renamed['opportunities'])->not->toContain($prefix . 'url_manager_not_found_opportunities_redirect_rule_id_foreign')
        ->and($renamed['foreign'])->toBe($driver === 'sqlite' ? [] : [$prefix . 'url_manager_not_found_opportunities_redirect_rule_fk'])
        ->and(urlManagerKeyNames())->toBe($renamed);

    if ($driver !== 'sqlite') {
        expect($renamed['opportunities'])->toBe(['primary', $prefix . 'url_manager_not_found_opportunities_redirect_rule_fk'])
            ->and(array_column(Schema::getForeignKeys(TableName::resolve('url_manager_not_found_opportunities')), 'on_delete'))->toBe(['set null']);
    }
});

it('changes no schema on a fresh install, where the keys already carry their names', function (): void {
    RequestedServerDatabase::use();
    createUrlManagerKeyTables(fresh: true);
    $before = urlManagerKeyNames();

    $statements = TimestampColumnScenario::alterStatements(runUrlManagerKeyRenameMigration(...));

    expect($statements)->toBe([])
        ->and(urlManagerKeyNames())->toBe($before);
});
