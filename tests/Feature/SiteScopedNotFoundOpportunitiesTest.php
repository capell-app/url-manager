<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Feature;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\UrlManager\Actions\ConvertNotFoundOpportunityToRedirectAction;
use Capell\UrlManager\Actions\ImportSeoSuiteBrokenLinksAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Data\ConvertNotFoundOpportunityData;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Override;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__) . '/Helpers.php';

final class SiteScopedNotFoundOpportunitiesTest extends AbstractTestCase
{
    use CreatesAdminUser;

    private Site $ownSite;

    private Site $otherSite;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://www.capell.test']);
        Schema::dropIfExists('broken_links');
        Schema::create('broken_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('page_id');
            $table->string('target_url');
            $table->integer('http_status')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        // MariaDB and MySQL commit the test transaction implicitly on DDL. Reopen
        // it so this test's rows still roll back and the actions' own
        // transactions get a real savepoint to roll back to.
        $pdo = DB::connection()->getPdo();

        if (DB::connection()->transactionLevel() > 0 && ! $pdo->inTransaction()) {
            $pdo->beginTransaction();
        }

        $this->ownSite = Site::factory()->create();
        $this->otherSite = Site::factory()->create();
    }

    public function test_a_site_scoped_editor_imports_and_sees_only_their_sites_broken_links(): void
    {
        $ownPage = Page::factory()->site($this->ownSite)->create();
        $otherPage = Page::factory()->site($this->otherSite)->create();
        $this->brokenLink($ownPage, '/own-retired-guide');
        $this->brokenLink($otherPage, '/other-site-private-launch');
        $foreign = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/other-site-miss', siteId: $this->key($this->otherSite)));
        $installWide = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/install-wide-miss'));

        $this->actingAsSiteEditor($this->ownSite);

        Livewire::test(NotFoundOpportunitiesPage::class)
            ->assertSuccessful()
            ->callTableAction('importSeoSuiteBrokenLinks')
            ->assertNotified()
            ->assertCanSeeTableRecords(NotFoundOpportunity::query()->where('site_id', $this->ownSite->getKey())->get())
            ->assertCanNotSeeTableRecords([$foreign, $installWide]);

        expect(NotFoundOpportunity::query()->where('source_url', '/own-retired-guide')->value('site_id'))->toBe($this->ownSite->getKey())
            ->and(NotFoundOpportunity::query()->where('source_url', '/other-site-private-launch')->exists())->toBeFalse();
    }

    public function test_a_site_scoped_editor_cannot_import_for_a_site_they_are_not_assigned_to(): void
    {
        $this->brokenLink(Page::factory()->site($this->otherSite)->create(), '/other-site-private-launch');
        $access = SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite));

        expect(fn (): mixed => ImportSeoSuiteBrokenLinksAction::run($access, $this->key($this->otherSite)))
            ->toThrow(AuthorizationException::class);

        expect(NotFoundOpportunity::query()->count())->toBe(0);
    }

    public function test_a_site_scoped_editor_cannot_convert_another_sites_opportunity_into_a_redirect(): void
    {
        $foreign = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/other-site-miss', siteId: $this->key($this->otherSite)));
        $installWide = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/install-wide-miss'));
        $own = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/own-miss', siteId: $this->key($this->ownSite)));
        $access = SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite));

        foreach ([$foreign, $installWide] as $opportunity) {
            expect(fn (): RedirectRule => ConvertNotFoundOpportunityToRedirectAction::run(
                new ConvertNotFoundOpportunityData($this->key($opportunity), '/elsewhere'),
                $access,
            ))->toThrow(AuthorizationException::class);
        }

        // The editor's list offers the conversion only for their own site's
        // opportunity; the action itself is covered outside a test transaction,
        // because redirect rules refuse to change inside one.
        Livewire::test(NotFoundOpportunitiesPage::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$foreign, $installWide])
            ->assertTableActionVisible('convert_to_redirect', $own);

        expect(RedirectRule::query()->count())->toBe(0);
    }

    public function test_the_import_pages_through_every_link_and_reports_new_and_already_tracked_counts(): void
    {
        $page = Page::factory()->site($this->ownSite)->create();

        foreach (range(1, 5) as $link) {
            $this->brokenLink($page, '/retired-' . $link);
        }

        $this->brokenLink($page, 'https://other-company.example/missing');
        $access = SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite));

        $first = ImportSeoSuiteBrokenLinksAction::run($access, batchSize: 2);
        $this->brokenLink($page, '/retired-6');
        $second = ImportSeoSuiteBrokenLinksAction::run($access, batchSize: 2);

        expect([$first->created, $first->alreadyTracked, $first->capacityReached])->toBe([5, 0, false])
            ->and([$second->created, $second->alreadyTracked, $second->capacityReached])->toBe([1, 5, false])
            ->and(NotFoundOpportunity::query()->count())->toBe(6)
            ->and(NotFoundOpportunity::query()->sum('hit_count'))->toEqual(0);
    }

    public function test_the_import_reports_when_the_tracked_url_limit_stops_it(): void
    {
        config(['capell-url-manager.not_found.max_tracked_urls' => 3]);
        $page = Page::factory()->site($this->ownSite)->create();

        foreach (range(1, 5) as $link) {
            $this->brokenLink($page, '/retired-' . $link);
        }

        $result = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite)), batchSize: 2);

        expect([$result->created, $result->alreadyTracked, $result->capacityReached])->toBe([3, 0, true])
            ->and(NotFoundOpportunity::query()->count())->toBe(3);
    }

    public function test_an_absolute_link_is_recorded_against_the_site_it_points_at_and_only_for_an_editor_of_that_site(): void
    {
        SiteDomain::factory()->site($this->ownSite)->create(['scheme' => null, 'domain' => 'own-site.test', 'path' => null]);
        SiteDomain::factory()->site($this->otherSite)->create(['scheme' => null, 'domain' => 'other-site.test', 'path' => null]);
        $ownPage = Page::factory()->site($this->ownSite)->create();
        $this->brokenLink($ownPage, 'https://other-site.test/missing');
        $this->brokenLink($ownPage, 'https://own-site.test/Retired-Guide/');

        $editorRun = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite)));

        expect([$editorRun->created, $editorRun->skippedOtherSite])->toBe([1, 1])
            ->and(NotFoundOpportunity::query()->where('source_url', '/missing')->exists())->toBeFalse()
            ->and(NotFoundOpportunity::query()->where('source_url', '/retired-guide')->value('site_id'))->toBe($this->ownSite->getKey());

        $globalRun = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor(urlManagerActor()));

        expect([$globalRun->created, $globalRun->alreadyTracked, $globalRun->skippedOtherSite])->toBe([1, 1, 0])
            ->and(NotFoundOpportunity::query()->where('source_url', '/missing')->value('site_id'))->toBe($this->otherSite->getKey());
    }

    public function test_a_wildcard_domain_never_claims_a_link_to_another_website(): void
    {
        SiteDomain::factory()->site($this->ownSite)->create(['scheme' => null, 'domain' => null, 'path' => null]);
        $ownPage = Page::factory()->site($this->ownSite)->create();
        $this->brokenLink($ownPage, 'https://external.example/missing');
        $this->brokenLink($ownPage, 'https://www.capell.test/retired-guide');

        $result = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor(urlManagerActor()));

        expect($result->created)->toBe(1)
            ->and(NotFoundOpportunity::query()->pluck('source_url')->all())->toBe(['/retired-guide'])
            ->and(NotFoundOpportunity::query()->value('site_id'))->toBe($this->ownSite->getKey());
    }

    public function test_a_deleted_site_never_owns_a_link_the_live_site_serves(): void
    {
        SiteDomain::factory()->site($this->ownSite)->create(['scheme' => null, 'domain' => 'shared.test', 'path' => null]);
        SiteDomain::factory()->site($this->otherSite)->create(['scheme' => null, 'domain' => 'shared.test', 'path' => '/b']);
        $ownPage = Page::factory()->site($this->ownSite)->create();
        $this->brokenLink($ownPage, 'https://shared.test/b/missing');
        $this->otherSite->delete();

        $result = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite)));

        expect([$result->created, $result->skippedOtherSite])->toBe([1, 0])
            ->and(NotFoundOpportunity::query()->where('source_url', '/b/missing')->value('site_id'))->toBe($this->ownSite->getKey());
    }

    public function test_sites_sharing_a_host_are_told_apart_by_their_mounted_path(): void
    {
        SiteDomain::factory()->site($this->ownSite)->create(['scheme' => null, 'domain' => 'shared.test', 'path' => '/a']);
        SiteDomain::factory()->site($this->otherSite)->create(['scheme' => null, 'domain' => 'shared.test', 'path' => '/b']);
        $ownPage = Page::factory()->site($this->ownSite)->create();
        $this->brokenLink($ownPage, 'https://shared.test/a/Retired-Guide/?ref=1');
        $this->brokenLink($ownPage, 'https://shared.test/b/other-miss');

        $editorRun = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite)));

        expect([$editorRun->created, $editorRun->skippedOtherSite])->toBe([1, 1])
            ->and(NotFoundOpportunity::query()->where('source_url', '/retired-guide')->value('site_id'))->toBe($this->ownSite->getKey())
            ->and(NotFoundOpportunity::query()->where('source_url', 'like', '%other-miss')->exists())->toBeFalse();

        $globalRun = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor(urlManagerActor()));

        expect([$globalRun->created, $globalRun->alreadyTracked, $globalRun->skippedOtherSite])->toBe([1, 1, 0])
            ->and(NotFoundOpportunity::query()->where('source_url', '/other-miss')->value('site_id'))->toBe($this->otherSite->getKey());
    }

    public function test_sites_sharing_a_host_are_told_apart_by_their_port(): void
    {
        SiteDomain::factory()->site($this->ownSite)->create(['scheme' => null, 'domain' => 'shared.test', 'path' => null]);
        SiteDomain::factory()->site($this->otherSite)->create(['scheme' => null, 'domain' => 'shared.test', 'path' => null, 'port' => 8443]);
        $ownPage = Page::factory()->site($this->ownSite)->create();
        $this->brokenLink($ownPage, 'https://shared.test/own-miss');
        $this->brokenLink($ownPage, 'https://shared.test:8443/other-miss');

        $globalRun = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor(urlManagerActor()));

        expect([$globalRun->created, $globalRun->skippedOtherSite])->toBe([2, 0])
            ->and(NotFoundOpportunity::query()->where('source_url', '/own-miss')->value('site_id'))->toBe($this->ownSite->getKey())
            ->and(NotFoundOpportunity::query()->where('source_url', '/other-miss')->value('site_id'))->toBe($this->otherSite->getKey());
    }

    public function test_a_link_to_a_site_root_is_the_home_page_and_an_unreadable_link_is_skipped_and_counted_without_stopping_the_import(): void
    {
        SiteDomain::factory()->site($this->ownSite)->create(['scheme' => null, 'domain' => 'own-site.test', 'path' => null]);
        $page = Page::factory()->site($this->ownSite)->create();
        $this->brokenLink($page, 'https://own-site.test');
        $this->brokenLink($page, 'https://own-site.test:99999/bad-port');
        $this->brokenLink($page, "/control\x01character");
        $this->brokenLink($page, '/after-the-bad-ones');

        $result = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor($this->actingAsSiteEditor($this->ownSite)), batchSize: 1);

        expect([$result->created, $result->skippedInvalid, $result->capacityReached])->toBe([2, 2, false])
            ->and(NotFoundOpportunity::query()->orderBy('source_url')->pluck('source_url')->all())->toBe(['/', '/after-the-bad-ones']);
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

    private function actingAsSiteEditor(Site $site): User
    {
        config()->set('permission.teams', true);
        $registrar = resolve(PermissionRegistrar::class);
        $registrar->teams = true;
        $user = $this->createUser();
        $registrar->setPermissionsTeamId($this->key($site));
        Role::findOrCreate('url_editor', 'web');
        $user->assignRoleForSite($site, 'url_editor');

        foreach ([UrlManagerPermission::ViewNotFoundOpportunitiesPage, UrlManagerPermission::ManageNotFoundOpportunities] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission->value, 'web'));
        }

        $registrar->forgetCachedPermissions();
        $this->actingAs($user);

        return $user;
    }

    private function brokenLink(Page $page, string $targetUrl): void
    {
        DB::table('broken_links')->insert([
            'page_id' => $page->getKey(),
            'target_url' => $targetUrl,
            'http_status' => 404,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function key(Model $model): int
    {
        $key = $model->getKey();

        throw_unless(is_int($key), RuntimeException::class, 'Expected an integer model key.');

        return $key;
    }
}
