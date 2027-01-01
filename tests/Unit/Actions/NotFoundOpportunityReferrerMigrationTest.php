<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\ReduceStoredReferrersAction;
use Capell\UrlManager\Console\Commands\ReduceStoredReferrersCommand;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The database server named for this run, or null for SQLite: the package's own test case always uses SQLite. */
function referrerUpgradeServer(): ?string
{
    $server = getenv('DB_CONNECTION');

    return in_array($server, ['mysql', 'mariadb', 'pgsql'], true) ? $server : null;
}

/**
 * Runs the callback against the pre-upgrade tables, on a connection of their own: SQLite in memory, or the server named
 * by DB_CONNECTION. MySQL and PostgreSQL compare and store a JSON column differently, so run this file on them as well
 * after changing how the stored rows are found or written.
 */
function withLegacyReferrerTables(Closure $callback): void
{
    $originalDefaultConnection = config('database.default');
    throw_unless(is_string($originalDefaultConnection), RuntimeException::class);
    $upgrade = referrerUpgradeServer() === null
        ? ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]
        : [
            ...(array) config('database.connections.' . referrerUpgradeServer()),
            'url' => null,
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT'),
            'database' => getenv('DB_DATABASE'),
            'username' => getenv('DB_USERNAME') ?: 'root',
            'password' => getenv('DB_PASSWORD') ?: 'password',
            'prefix' => 'referrer_upgrade_',
        ];
    Config::set('database.connections.url_manager_referrer_upgrade', $upgrade);
    Config::set('database.connections.url_manager_referrer_visitor', $upgrade);
    DB::purge('url_manager_referrer_upgrade');
    Config::set('database.default', 'url_manager_referrer_upgrade');

    try {
        Schema::dropIfExists('url_manager_not_found_opportunities');
        Schema::dropIfExists('url_manager_redirect_hits');
        Schema::create('url_manager_not_found_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->string('source_url');
            $table->string('suggested_target_url')->nullable();
            $table->json('context')->nullable();
        });
        Schema::create('url_manager_redirect_hits', function (Blueprint $table): void {
            $table->id();
            $table->string('referer_url', 2048)->nullable();
        });

        $callback();
    } finally {
        Schema::dropIfExists('url_manager_not_found_opportunities');
        Schema::dropIfExists('url_manager_redirect_hits');
        DB::purge('url_manager_referrer_upgrade');
        DB::purge('url_manager_referrer_visitor');
        Config::set('database.default', $originalDefaultConnection);
    }
}

/**
 * The connection of somebody else using the site meanwhile. SQLite in memory has only the one.
 */
function referrerVisitorConnection(): Connection
{
    return DB::connection(referrerUpgradeServer() === null ? null : 'url_manager_referrer_visitor');
}

/** The stored context, whatever spacing and order of keys the database keeps it in. */
function storedReferrerContext(stdClass $row): mixed
{
    return $row->context === null ? null : json_decode((string) $row->context, false, flags: JSON_THROW_ON_ERROR);
}

function runReferrerMigration(string $name, string $direction = 'up'): void
{
    $migration = require __DIR__ . '/../../../database/migrations/' . $name . '.php';
    assert(is_object($migration) && method_exists($migration, $direction));

    $migration->{$direction}();
}

it('moves a legacy raw referer into the referrer column without its query string, matrix parameters or fragment', function (): void {
    withLegacyReferrerTables(function (): void {
        DB::table('url_manager_not_found_opportunities')->insert([
            ['source_url' => '/a', 'context' => json_encode(['source' => 'frontend_404_middleware', 'referer' => 'https://Partner.example/links?session=abc123#top'])],
            ['source_url' => '/c', 'context' => json_encode(['referer' => null, 'source' => 'seo_suite_broken_link'])],
            ['source_url' => '/d', 'context' => json_encode(['source' => 'seo_suite_broken_link'])],
            ['source_url' => '/e', 'context' => null],
            ['source_url' => '/f', 'context' => json_encode(['referer' => 'https://x.test/reset;jsessionid=Z?x=1'])],
        ]);

        $name = '2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table';
        runReferrerMigration($name);
        runReferrerMigration($name);

        $rows = DB::table('url_manager_not_found_opportunities')->orderBy('id')->get()->keyBy('source_url');
        $row = static fn (string $source): stdClass => $rows->get($source) ?? throw new RuntimeException('Missing row ' . $source);

        expect(Schema::hasColumn('url_manager_not_found_opportunities', 'last_referrer_url'))->toBeTrue()
            ->and($row('/a')->last_referrer_url)->toBe('https://partner.example/links')
            ->and(json_decode((string) $row('/a')->context, true))->toBe(['source' => 'frontend_404_middleware'])
            ->and(json_decode((string) $row('/c')->context, true))->toBe(['source' => 'seo_suite_broken_link'])
            ->and($row('/d')->last_referrer_url)->toBeNull()
            ->and($row('/e')->context)->toBeNull()
            ->and($row('/f')->last_referrer_url)->toBe('https://x.test/reset')
            ->and($row('/f')->context)->toBeNull();

        runReferrerMigration($name, 'down');

        expect(Schema::hasColumn('url_manager_not_found_opportunities', 'last_referrer_url'))->toBeFalse();
    });
});

it('discards a raw referer the rules reject and never replaces a referrer already in the column', function (): void {
    withLegacyReferrerTables(function (): void {
        DB::table('url_manager_not_found_opportunities')->insert([
            ['source_url' => '/rejected', 'context' => json_encode(['referer' => 'android-app://com.example/?token=1', 'source' => 'frontend_404_middleware'])],
            ['source_url' => '/recorded', 'context' => null],
        ]);
        $name = '2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table';
        runReferrerMigration($name);

        // A newer row: the column was written by the new code, then a stale raw header reappears
        // (a restore, or old release code writing during a rolling deploy).
        DB::table('url_manager_not_found_opportunities')->where('source_url', '/recorded')->update([
            'last_referrer_url' => 'https://recent.example/page',
            'context' => json_encode(['referer' => 'https://old.example/page?x=1']),
        ]);
        runReferrerMigration($name);

        $rejected = DB::table('url_manager_not_found_opportunities')->where('source_url', '/rejected')->first();
        $recorded = DB::table('url_manager_not_found_opportunities')->where('source_url', '/recorded')->first();
        assert($rejected instanceof stdClass && $recorded instanceof stdClass);

        expect($rejected->last_referrer_url)->toBeNull()
            ->and(json_decode((string) $rejected->context, true))->toBe(['source' => 'frontend_404_middleware'])
            ->and($recorded->last_referrer_url)->toBe('https://recent.example/page')
            ->and($recorded->context)->toBeNull();
    });
});

it('reduces stored redirect hit referrers exactly as new hits are recorded', function (): void {
    withLegacyReferrerTables(function (): void {
        DB::table('url_manager_redirect_hits')->insert([
            ['referer_url' => 'https://mail.example/inbox/42;jsessionid=ABC?token=secret#top'],
            ['referer_url' => 'https://clean.example/page'],
            ['referer_url' => 'android-app://com.example/'],
            ['referer_url' => null],
        ]);

        $name = '2026_10_21_120100_reduce_stored_redirect_hit_referrers';
        runReferrerMigration($name);
        runReferrerMigration($name);

        expect(DB::table('url_manager_redirect_hits')->orderBy('id')->pluck('referer_url')->all())
            ->toBe(['https://mail.example/inbox/42', 'https://clean.example/page', null, null]);
    });
});

it('reduces many redirect hits in id-ordered chunks with bulk updates and does nothing on a repeat run', function (): void {
    withLegacyReferrerTables(function (): void {
        $rows = [];
        for ($i = 1; $i <= (ReduceStoredReferrersAction::ChunkSize * 2) + 200; $i++) {
            $rows[] = ['referer_url' => $i % 10 === 0 ? 'ftp://junk.example/' . $i : 'https://mail.example/inbox?message=' . $i];
        }

        foreach (array_chunk($rows, 400) as $batch) {
            DB::table('url_manager_redirect_hits')->insert($batch);
        }

        $updates = 0;
        DB::listen(static function ($query) use (&$updates): void {
            if (str_starts_with(strtolower($query->sql), 'update')) {
                $updates++;
            }
        });

        $first = ReduceStoredReferrersAction::run();
        $firstUpdates = $updates;
        $second = ReduceStoredReferrersAction::run();

        expect($first['hits'])->toBe(1200)
            ->and($firstUpdates)->toBe(6)
            ->and($second['hits'])->toBe(0)
            ->and($updates)->toBe($firstUpdates)
            ->and(DB::table('url_manager_redirect_hits')->whereNotNull('referer_url')->distinct()->pluck('referer_url')->all())
            ->toBe(['https://mail.example/inbox'])
            ->and(DB::table('url_manager_redirect_hits')->whereNull('referer_url')->count())->toBe(120);
    });
});

it('reduces opportunity contexts of mixed shapes across chunk boundaries and preserves their structure', function (): void {
    withLegacyReferrerTables(function (): void {
        $total = (ReduceStoredReferrersAction::ChunkSize * 2) + 120;
        $rows = [];
        for ($i = 1; $i <= $total; $i++) {
            $rows[] = match ($i % 6) {
                0 => ['source_url' => '/n' . $i, 'context' => null],
                1 => ['source_url' => '/n' . $i, 'context' => '{"source":"frontend_404_middleware","referer":"https://a.example/p?x=' . $i . '","meta":{},"tags":[]}'],
                2 => ['source_url' => '/n' . $i, 'context' => '{"referer":12345,"source":"s"}'],
                3 => ['source_url' => '/n' . $i, 'context' => '["not","an","object"]'],
                4 => ['source_url' => '/n' . $i, 'context' => '{"referer":"android-app://x/?t=1"}'],
                default => ['source_url' => '/n' . $i, 'context' => '{"source":"clean"}'],
            };
        }

        foreach (array_chunk($rows, 300) as $batch) {
            DB::table('url_manager_not_found_opportunities')->insert($batch);
        }

        Schema::table('url_manager_not_found_opportunities', function (Blueprint $table): void {
            $table->string('last_referrer_url', 2048)->nullable();
        });
        DB::table('url_manager_not_found_opportunities')->where('source_url', '/n7')->update(['last_referrer_url' => 'https://already.example/recorded']);

        $changed = ReduceStoredReferrersAction::run()['opportunities'];
        $again = ReduceStoredReferrersAction::run()['opportunities'];

        $row = static fn (string $source): stdClass => DB::table('url_manager_not_found_opportunities')->where('source_url', $source)->first() ?? throw new RuntimeException($source);

        // Shapes 1 (moved), 2 (non-string dropped) and 4 (rejected dropped) change; the rest do not.
        $expectedChanges = count(array_filter(range(1, $total), static fn (int $i): bool => in_array($i % 6, [1, 2, 4], true)));

        expect($changed)->toBe($expectedChanges)
            ->and($again)->toBe(0)
            ->and($row('/n13')->last_referrer_url)->toBe('https://a.example/p')
            ->and(storedReferrerContext($row('/n13')))->toEqual(json_decode('{"source":"frontend_404_middleware","meta":{},"tags":[]}'))
            ->and($row('/n7')->last_referrer_url)->toBe('https://already.example/recorded')
            ->and(storedReferrerContext($row('/n7')))->toEqual(json_decode('{"source":"frontend_404_middleware","meta":{},"tags":[]}'))
            ->and(storedReferrerContext($row('/n14')))->toEqual(json_decode('{"source":"s"}'))
            ->and($row('/n14')->last_referrer_url)->toBeNull()
            ->and(storedReferrerContext($row('/n9')))->toEqual(json_decode('["not","an","object"]'))
            ->and($row('/n16')->context)->toBeNull()
            ->and($row('/n6')->context)->toBeNull()
            ->and(storedReferrerContext($row('/n5')))->toEqual(json_decode('{"source":"clean"}'))
            ->and(DB::table('url_manager_not_found_opportunities')->where('context', 'like', '%referer%')->count())->toBe(0);
    });
});

it('does not overwrite a hit recorded by current code between the read and the write', function (): void {
    withLegacyReferrerTables(function (): void {
        Schema::table('url_manager_not_found_opportunities', function (Blueprint $table): void {
            $table->string('last_referrer_url', 2048)->nullable();
        });
        DB::table('url_manager_not_found_opportunities')->insert([
            ['source_url' => '/raced', 'context' => '{"source":"frontend_404_middleware","referer":"https://old.example/a?x=1"}'],
            ['source_url' => '/calm', 'context' => '{"referer":"https://calm.example/b?x=1"}'],
        ]);

        $visited = false;
        DB::listen(static function (QueryExecuted $query) use (&$visited): void {
            if ($visited || preg_match('/^select .* from \W\w*not_found_opportunities\W/i', $query->sql) !== 1) {
                return;
            }

            $visited = true;
            // Current code records a direct hit (context only) for the first row after the cleanup read it.
            referrerVisitorConnection()->table('url_manager_not_found_opportunities')->where('source_url', '/raced')->update([
                'context' => '{"source":"frontend_404_middleware"}',
            ]);
        });

        $changed = ReduceStoredReferrersAction::run()['opportunities'];
        $raced = DB::table('url_manager_not_found_opportunities')->where('source_url', '/raced')->first();
        $calm = DB::table('url_manager_not_found_opportunities')->where('source_url', '/calm')->first();
        assert($raced instanceof stdClass && $calm instanceof stdClass);

        expect($visited)->toBeTrue()
            ->and($changed)->toBe(1)
            ->and($raced->last_referrer_url)->toBeNull()
            ->and(storedReferrerContext($raced))->toEqual((object) ['source' => 'frontend_404_middleware'])
            ->and($calm->last_referrer_url)->toBe('https://calm.example/b')
            ->and($calm->context)->toBeNull();
    });
});

it('keeps what a visitor records while the cleanup is writing', function (): void {
    if (referrerUpgradeServer() === null) {
        $this->markTestSkipped('SQLite in memory has one connection; run with DB_CONNECTION=mysql, mariadb or pgsql.');
    }

    withLegacyReferrerTables(function (): void {
        Schema::table('url_manager_not_found_opportunities', function (Blueprint $table): void {
            $table->string('last_referrer_url', 2048)->nullable();
        });
        DB::table('url_manager_not_found_opportunities')->insert([
            ['source_url' => '/raced', 'context' => '{"referer":"https://old.example/a?x=1"}'],
        ]);
        $visitor = referrerVisitorConnection();
        $visitor->statement($visitor->getDriverName() === 'pgsql' ? "set lock_timeout = '1s'" : 'set session innodb_lock_wait_timeout = 1');

        $recorded = null;
        DB::connection()->beforeExecuting(static function (string $sql) use ($visitor, &$recorded): void {
            if ($recorded !== null || ! str_starts_with(strtolower($sql), 'update')) {
                return;
            }

            try {
                $recorded = $visitor->table('url_manager_not_found_opportunities')->where('source_url', '/raced')
                    ->update(['last_referrer_url' => 'https://new.example/page']) === 1;
            } catch (QueryException) {
                // Told to wait its turn; a real visitor is recorded as soon as the cleanup has written the row.
                $recorded = false;
            }
        });

        ReduceStoredReferrersAction::run();
        $stored = DB::table('url_manager_not_found_opportunities')->value('last_referrer_url');

        expect($recorded)->not->toBeNull()
            ->and($stored)->toBe($recorded ? 'https://new.example/page' : 'https://old.example/a');
    });
});

it('puts a site right that upgraded without effect, and says how many rows it changed', function (): void {
    withLegacyReferrerTables(function (): void {
        runReferrerMigration('2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table');
        DB::table('url_manager_not_found_opportunities')->insert([
            ['source_url' => '/a', 'context' => '{"source":"frontend_404_middleware","referer":"https://partner.example/a?session=1"}'],
            ['source_url' => '/b', 'context' => '{"source":"frontend_404_middleware","referer":"https://partner.example/b?session=2"}'],
            ['source_url' => '/c', 'context' => '{"source":"frontend_404_middleware"}'],
        ]);
        Artisan::registerCommand(resolve(ReduceStoredReferrersCommand::class));

        Artisan::call('url-manager:reduce-referrers');
        $first = Artisan::output();
        $rows = DB::table('url_manager_not_found_opportunities')->orderBy('id')->get();
        Artisan::call('url-manager:reduce-referrers');
        $second = Artisan::output();

        expect($first)->toContain(__('capell-url-manager::action.reduce_referrers_result', ['hits' => 0, 'opportunities' => 2]))
            ->and($rows->pluck('last_referrer_url')->all())->toBe(['https://partner.example/a', 'https://partner.example/b', null])
            ->and($rows->contains(static fn (stdClass $row): bool => str_contains((string) $row->context, 'session')))->toBeFalse()
            ->and($second)->toContain(__('capell-url-manager::action.reduce_referrers_result', ['hits' => 0, 'opportunities' => 0]))
            ->and(DB::table('url_manager_not_found_opportunities')->orderBy('id')->get())->toEqual($rows);
    });
});

it('resumes after an interrupted run because rows already reduced are never touched', function (): void {
    withLegacyReferrerTables(function (): void {
        DB::table('url_manager_redirect_hits')->insert([
            ['referer_url' => 'https://done.example/a'],
            ['referer_url' => 'https://todo.example/b?x=1'],
        ]);

        expect(ReduceStoredReferrersAction::run()['hits'])->toBe(1)
            ->and(DB::table('url_manager_redirect_hits')->orderBy('id')->pluck('referer_url')->all())
            ->toBe(['https://done.example/a', 'https://todo.example/b']);
    });
});

it('exposes the cleanup as a command for the repeat run after a rolling deploy', function (): void {
    withLegacyReferrerTables(function (): void {
        DB::table('url_manager_redirect_hits')->insert([['referer_url' => 'https://late.example/old?token=1']]);
        runReferrerMigration('2026_10_21_120000_add_last_referrer_url_to_url_manager_not_found_opportunities_table');

        Artisan::registerCommand(resolve(ReduceStoredReferrersCommand::class));

        $exit = Artisan::call('url-manager:reduce-referrers');

        expect($exit)->toBe(0)
            ->and(Artisan::output())->toContain(__('capell-url-manager::action.reduce_referrers_result', ['hits' => 1, 'opportunities' => 0]))
            ->and(DB::table('url_manager_redirect_hits')->value('referer_url'))->toBe('https://late.example/old');
    });
});
