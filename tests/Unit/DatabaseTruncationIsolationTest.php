<?php

declare(strict_types=1);

use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('refreshes cached truncation tables after a fresh migration removes an earlier schema', function (): void {
    Schema::create('retired_fixture_table', static function (Blueprint $table): void {
        $table->id();
    });
    // Prime this fixture's stale cache independently of earlier test boots.
    $cache = new ReflectionProperty($this, 'allTables');
    $cache->setValue(null, []);

    $tables = $this->getAllTablesForConnection(DB::connection(), null);
    expect(array_column($tables, 'name'))->toContain('retired_fixture_table');

    RefreshDatabaseState::$migrated = false;
    $this->truncateDatabaseTables();
    expect(Schema::hasTable('retired_fixture_table'))->toBeFalse();

    // The following test boot truncates the migrated schema in the same worker.
    $this->truncateDatabaseTables();
    expect(Schema::hasTable((new RedirectRule)->getTable()))->toBeTrue();
});
