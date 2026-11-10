<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Feature;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Exceptions\NotFoundOpportunityCapacityReachedException;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Closure;
use Illuminate\Support\Facades\DB;
use Livewire\LivewireServiceProvider;
use Override;
use Throwable;

/**
 * Two real database connections race on MariaDB/MySQL. The first request admits
 * a new URL and holds its transaction open; a second process, on its own
 * connection, tries to admit at the same time. The database must serialise them
 * so the bound and the one-row-per-URL rule hold without any application lock.
 *
 * SQLite has a single writer, so it cannot express this race; the suite runs it
 * with DB_CONNECTION=mysql against MariaDB 10.11.
 */
final class NotFoundCapacityConcurrencyTest extends AbstractTestCase
{
    private const string FIRST = 'race_first';

    private const string SECOND = 'race_second';

    /** @var list<string> */
    private array $raceUrls = [];

    private string $originalDefault = '';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs two concurrent MariaDB/MySQL connections and pcntl; run with DB_CONNECTION=mysql.');
        }

        $this->originalDefault = DB::getDefaultConnection();
        $base = config('database.connections.' . $this->originalDefault);
        config([
            'database.connections.' . self::FIRST => $base,
            'database.connections.' . self::SECOND => $base,
        ]);
        DB::setDefaultConnection(self::FIRST);
        $this->resetCapacity();
    }

    #[Override]
    protected function tearDown(): void
    {
        if ($this->originalDefault !== '') {
            $first = DB::connection(self::FIRST);

            if ($first->transactionLevel() > 0) {
                $first->rollBack(0);
            }

            $first->table('url_manager_not_found_opportunities')->whereIn('source_url', $this->raceUrls)->delete();
            $this->resetCapacity();
            DB::setDefaultConnection($this->originalDefault);
            DB::purge(self::FIRST);
        }

        parent::tearDown();
    }

    public function test_a_concurrent_admission_on_another_connection_cannot_take_a_slot_beyond_the_limit(): void
    {
        config(['capell-url-manager.not_found.max_tracked_urls' => $this->committedCount() + 1]);

        DB::connection(self::FIRST)->beginTransaction();
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData($this->raceUrl('/race-first-new-url')));

        $secondUrl = $this->raceUrl('/race-second-new-url');
        $second = $this->inSecondProcess(fn (): string => $this->admit($secondUrl));

        expect($second->waitedForFirst())->toBeTrue();

        DB::connection(self::FIRST)->commit();

        expect($second->result())->toBe('capacity')
            ->and($this->committedUrls())->toBe(['/race-first-new-url'])
            ->and(DB::connection(self::FIRST)->table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->value('tracked'))->toBe($this->committedCount());
    }

    public function test_a_concurrent_first_miss_for_the_same_site_less_url_on_another_connection_counts_once(): void
    {
        config(['capell-url-manager.not_found.max_tracked_urls' => $this->committedCount() + 10]);

        DB::connection(self::FIRST)->beginTransaction();
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData($this->raceUrl('/race-same-url')));

        $second = $this->inSecondProcess(fn (): string => $this->admit('/race-same-url'));

        expect($second->waitedForFirst())->toBeTrue();

        DB::connection(self::FIRST)->commit();

        expect($second->result())->toBe('recorded')
            ->and($this->committedUrls())->toBe(['/race-same-url'])
            ->and(DB::connection(self::FIRST)->table('url_manager_not_found_opportunities')->where('source_url', '/race-same-url')->value('hit_count'))->toBe(2)
            ->and(DB::connection(self::FIRST)->table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->value('tracked'))->toBe($this->committedCount());
    }

    public function test_a_recount_inside_an_ambient_transaction_sees_rows_committed_after_its_snapshot(): void
    {
        config(['capell-url-manager.not_found.max_tracked_urls' => $this->committedCount() + 1]);

        // The ambient transaction takes its REPEATABLE READ snapshot before the other request commits.
        DB::connection(self::FIRST)->beginTransaction();
        DB::connection(self::FIRST)->table('url_manager_not_found_opportunities')->count();

        $secondUrl = $this->raceUrl('/race-committed-meanwhile');
        $second = $this->inSecondProcess(fn (): string => $this->admit($secondUrl));
        expect($second->result())->toBe('recorded');

        // The counter is now full, so this admission recounts: it must see the committed row.
        $outcome = $this->admit($this->raceUrl('/race-stale-snapshot'));
        DB::connection(self::FIRST)->commit();

        expect($outcome)->toBe('capacity')
            ->and($this->committedUrls())->toBe(['/race-committed-meanwhile'])
            ->and(DB::connection(self::FIRST)->table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->value('tracked'))->toBe($this->committedCount());
    }

    #[Override]
    protected function getPackageServiceName(): string
    {
        return 'capell-url-manager';
    }

    /** @return list<class-string> */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...array_values(parent::getPackageProviders($app)), AdminServiceProvider::class, FrontendServiceProvider::class, UrlManagerServiceProvider::class, AdminPanelProvider::class, LivewireServiceProvider::class];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);
        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FrontendServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    }

    private function admit(string $url): string
    {
        try {
            RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData($url));

            return 'recorded';
        } catch (NotFoundOpportunityCapacityReachedException) {
            return 'capacity';
        }
    }

    private function raceUrl(string $url): string
    {
        $this->raceUrls[] = $url;

        return $url;
    }

    /**
     * Forks a second request onto its own connection. The child never touches the
     * parent's connections and ends with SIGKILL, so no destructor closes a socket
     * the parent still uses; it reports through a file.
     *
     * @param  Closure(): string  $work
     */
    private function inSecondProcess(Closure $work): NotFoundCapacityRaceProcess
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'url-manager-race-');
        $pid = pcntl_fork();

        if ($pid === 0) {
            try {
                DB::setDefaultConnection(self::SECOND);
                $result = $work();
            } catch (Throwable $exception) {
                $result = 'error: ' . $exception::class . ': ' . $exception->getMessage();
            }

            file_put_contents($file, $result);
            posix_kill(posix_getpid(), SIGKILL);
        }

        return new NotFoundCapacityRaceProcess($pid, $file);
    }

    private function committedCount(): int
    {
        return DB::connection(self::FIRST)->table('url_manager_not_found_opportunities')->count();
    }

    /**
     * @return list<string>
     */
    private function committedUrls(): array
    {
        /** @var list<string> */
        return DB::connection(self::FIRST)->table('url_manager_not_found_opportunities')
            ->whereIn('source_url', $this->raceUrls)
            ->orderBy('source_url')
            ->pluck('source_url')
            ->all();
    }

    private function resetCapacity(): void
    {
        $connection = DB::connection(self::FIRST);
        $connection->table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->updateOrInsert(
            ['id' => 1],
            ['tracked' => $connection->table('url_manager_not_found_opportunities')->count()],
        );
    }
}

/**
 * The forked second request: whether it was still blocked behind the first
 * connection, and what it reported once it finished.
 */
final readonly class NotFoundCapacityRaceProcess
{
    public function __construct(private int $pid, private string $file) {}

    /** Still running after a full second: blocked on the first connection's locks. */
    public function waitedForFirst(): bool
    {
        usleep(1_000_000);

        return pcntl_waitpid($this->pid, $status, WNOHANG) === 0 && (string) file_get_contents($this->file) === '';
    }

    public function result(): string
    {
        pcntl_waitpid($this->pid, $status);
        $result = (string) file_get_contents($this->file);
        @unlink($this->file);

        return $result;
    }
}
