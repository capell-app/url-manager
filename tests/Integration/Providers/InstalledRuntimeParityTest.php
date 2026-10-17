<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\InstalledRuntimeParity;
use Illuminate\Foundation\Application;

it('matches fresh installed boot after in-process installation and repeated refresh', function (): void {
    InstalledRuntimeParity::assertPackage('url-manager', static function (Application $app): void {
        $core = CapellCore::getFacadeRoot();
        throw_unless(is_object($core), RuntimeException::class);
        $registrations = new ReflectionProperty($core, 'protectedTables')->getValue($core);
        throw_unless(is_array($registrations), RuntimeException::class);
        $tables = array_map(static fn (mixed $table): mixed => $table instanceof Closure ? $app->call($table) : $table, $registrations);
        $expected = ['url_manager_redirect_rules', 'url_manager_redirect_hits', 'url_manager_not_found_opportunities'];

        expect(array_values(array_filter($tables, static fn (mixed $table): bool => in_array($table, $expected, true))))->toBe($expected);
    });
});

it('keeps protected table registrations absent before installation', function (): void {
    $inventory = InstalledRuntimeParity::inventory('url-manager', installed: false);
    $tables = $inventory['protected-table-registrations'];
    throw_unless(is_array($tables), RuntimeException::class);
    $owned = ['url_manager_redirect_rules', 'url_manager_redirect_hits', 'url_manager_not_found_opportunities'];

    expect(array_values(array_filter($tables, static fn (mixed $table): bool => in_array($table, $owned, true))))->toBe([]);
});
