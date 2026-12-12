<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Feature;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Iterator;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;

final class DeleteModalCopyTest extends AbstractTestCase
{
    use CreatesAdminUser;

    /** @return Iterator<string, array{class-string<Component>, Closure(): Model, string, string, string, bool}> */
    public static function deleteActions(): Iterator
    {
        yield 'RedirectRulesTable DeleteAction' => [RedirectRulesPage::class, fn (): Model => RedirectRule::query()->create(['source_url' => '/old-modal', 'source_hash' => hash('sha256', '/old-modal'), 'target_url' => '/new-modal', 'target_hash' => hash('sha256', '/new-modal'), 'match_type' => 'exact', 'status' => 'active']), 'table', 'delete', 'capell-url-manager::redirect_rule.delete_modal', false];
    }

    public function test_it_says_what_redirect_rules_are_for_when_there_are_none_yet(): void
    {
        $this->actingAsAdmin();

        Livewire::test(RedirectRulesPage::class)
            ->assertSee('No redirect rules yet')
            ->assertDontSee('Try adjusting your search or filters');
    }

    public function test_it_says_nothing_matches_when_a_status_filter_excludes_an_existing_redirect(): void
    {
        $this->actingAsAdmin();
        $rule = RedirectRule::query()->create(['source_url' => '/legacy', 'source_hash' => hash('sha256', '/legacy'), 'target_url' => '/current', 'target_hash' => hash('sha256', '/current'), 'match_type' => 'exact', 'status' => 'active']);

        Livewire::test(RedirectRulesPage::class)
            ->assertCanSeeTableRecords([$rule])
            ->filterTable('status', 'inactive')
            ->assertCountTableRecords(0)
            ->assertSee('Nothing matches your search or filters');
    }

    /**
     * @param  class-string<Component>  $page
     * @param  Closure(): Model  $makeRecord
     */
    #[DataProvider('deleteActions')]
    public function test_it_renders_translated_delete_consequences(string $page, Closure $makeRecord, string $mode, string $actionName, string $translation, bool $force): void
    {
        $this->actingAsAdmin();
        $heading = __($translation . '.heading');
        $description = __($translation . '.description');

        expect($heading)->toBeString()->not->toBeEmpty()->not->toBe($translation . '.heading')
            ->and($description)->toBeString()->not->toBeEmpty()->not->toBe($translation . '.description');

        $record = $makeRecord();
        if ($force) {
            $record->delete();
        }

        $parameters = $mode === 'page' ? ['record' => $record->getRouteKey()] : [];
        $component = Livewire::test($page, $parameters)->assertSuccessful();
        if ($mode === 'page') {
            $component->mountAction($actionName);
        } else {
            if ($force) {
                $component->filterTable('trashed', true);
            }

            if ($mode === 'bulk') {
                $component->mountTableBulkAction($actionName, [$record->getKey()]);
            } else {
                $component->mountTableAction($actionName, $record);
            }
        }

        $component->assertMountedActionModalSee($heading)->assertMountedActionModalSee($description);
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
}
