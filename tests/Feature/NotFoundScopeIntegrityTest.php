<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Feature;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\UrlManager\Actions\ReconcileNotFoundOpportunityLanguagesAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Exceptions\NotFoundOpportunityCapacityReachedException;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\LivewireServiceProvider;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/**
 * The 404 table's one-row-per-URL rule and its capacity counter must survive the
 * parents of a row going away: a language deleted for good (the foreign key only
 * nulls language_id) and a site deleted with its rows (the foreign key cascades).
 */
final class NotFoundScopeIntegrityTest extends AbstractTestCase
{
    public function test_deleting_a_language_moves_its_opportunities_onto_the_no_language_scope_and_merges_collisions(): void
    {
        $site = Site::factory()->create();
        $language = Language::factory()->create();
        $siteId = $this->key($site);
        $languageId = $this->key($language);

        $scoped = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId, languageId: $languageId));
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId, languageId: $languageId));
        $unscoped = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId));
        $loner = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/language-only-miss', siteId: $siteId, languageId: $languageId));

        $language->forceDelete();

        $rows = NotFoundOpportunity::query()->orderBy('source_url')->get();

        expect($rows->pluck('source_url')->all())->toBe(['/language-only-miss', '/shared-miss'])
            ->and($rows->pluck('language_id')->all())->toBe([null, null])
            ->and($rows->pluck('language_scope_key')->all())->toBe([0, 0])
            ->and($rows->firstWhere('source_url', '/shared-miss')?->hit_count)->toBe(3)
            ->and($rows->firstWhere('source_url', '/language-only-miss')?->getKey())->toBe($loner->getKey())
            ->and(NotFoundOpportunity::query()->whereKey([$scoped->getKey(), $unscoped->getKey()])->count())->toBe(1)
            ->and($this->trackedCounter())->toBe(2);

        // The URL is still one row: a new miss counts against it.
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId));

        expect(NotFoundOpportunity::query()->where('source_url', '/shared-miss')->count())->toBe(1)
            ->and(NotFoundOpportunity::query()->where('source_url', '/shared-miss')->value('hit_count'))->toBe(4);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_redirect_that_was_made_for_an_address_is_kept_when_its_language_is_deleted(bool $isOldestRow): void
    {
        $site = Site::factory()->create();
        $language = Language::factory()->create();
        $siteId = $this->key($site);
        $rule = RedirectRule::query()->create([
            'site_id' => $siteId,
            'source_url' => '/shared-miss',
            'source_hash' => hash('sha256', '/shared-miss'),
            'target_url' => '/new-address',
            'target_hash' => hash('sha256', '/new-address'),
            'status_code' => 301,
        ]);

        $oldest = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId, languageId: $this->key($language)));
        $newest = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId));
        $handled = $isOldestRow ? $oldest : $newest;
        $handled->forceFill(['redirect_rule_id' => $rule->getKey()])->save();

        $language->forceDelete();

        expect(NotFoundOpportunity::query()->pluck('redirect_rule_id')->all())->toBe([$rule->getKey()]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_an_address_that_somebody_ignored_stays_ignored_when_its_language_is_deleted(bool $isOldestRow): void
    {
        $site = Site::factory()->create();
        $language = Language::factory()->create();
        $siteId = $this->key($site);

        $oldest = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId, languageId: $this->key($language)));
        $newest = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/shared-miss', siteId: $siteId));
        $ignored = $isOldestRow ? $oldest : $newest;
        $ignored->forceFill(['status' => NotFoundOpportunityStatus::Ignored])->save();

        $language->forceDelete();

        expect(NotFoundOpportunity::query()->sole()->status)->toBe(NotFoundOpportunityStatus::Ignored);
    }

    public function test_rows_orphaned_by_a_delete_that_bypassed_the_model_are_repaired(): void
    {
        $siteId = $this->key(Site::factory()->create());
        $language = Language::factory()->create();
        $languageId = $this->key($language);

        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/orphan-miss', siteId: $siteId, languageId: $languageId));
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/orphan-miss', siteId: $siteId));

        // What the foreign key alone leaves behind: language_id nulled, key stale.
        DB::table('url_manager_not_found_opportunities')->where('language_id', $languageId)->update(['language_id' => null]);

        expect(ReconcileNotFoundOpportunityLanguagesAction::run())->toBe(1)
            ->and(NotFoundOpportunity::query()->count())->toBe(1)
            ->and(NotFoundOpportunity::query()->value('hit_count'))->toBe(2)
            ->and(NotFoundOpportunity::query()->value('language_scope_key'))->toBe(0)
            ->and($this->trackedCounter())->toBe(1);
    }

    public function test_a_full_counter_is_reconciled_after_a_site_delete_cascades_its_opportunities_away(): void
    {
        config(['capell-url-manager.not_found.max_tracked_urls' => 2]);
        $site = Site::factory()->create();

        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/one', siteId: $this->key($site)));
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/two', siteId: $this->key($site)));

        $site->forceDelete();

        expect(NotFoundOpportunity::query()->count())->toBe(0);

        $admitted = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/three'));

        expect($admitted->exists)->toBeTrue()
            ->and($this->trackedCounter())->toBe(1);
    }

    public function test_a_genuinely_full_table_still_refuses_a_new_url_after_reconciling(): void
    {
        config(['capell-url-manager.not_found.max_tracked_urls' => 2]);

        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/one'));
        RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/two'));

        expect(fn (): NotFoundOpportunity => RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/three')))
            ->toThrow(NotFoundOpportunityCapacityReachedException::class)
            ->and($this->trackedCounter())->toBe(2)
            ->and(NotFoundOpportunity::query()->count())->toBe(2);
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

    private function trackedCounter(): int
    {
        $tracked = DB::table(RecordNotFoundOpportunityAction::CAPACITY_TABLE)->where('id', 1)->value('tracked');

        return is_numeric($tracked) ? (int) $tracked : -1;
    }

    private function key(Model $model): int
    {
        $key = $model->getKey();

        throw_unless(is_int($key), RuntimeException::class, 'Expected an integer model key.');

        return $key;
    }
}
