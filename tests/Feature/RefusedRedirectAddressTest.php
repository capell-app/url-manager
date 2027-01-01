<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Feature;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\UrlManager\Actions\BuildNotFoundRedirectSuggestionsAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;

final class RefusedRedirectAddressTest extends AbstractTestCase
{
    use CreatesAdminUser;

    /** @return array<string, array{string}> */
    public static function unusableTargets(): array
    {
        return [
            'without a slash' => ['about-us'],
            'the broken link itself' => ['/missing'],
            'a website that is not allowed' => ['https://elsewhere.example/page'],
        ];
    }

    public function test_a_removed_page_without_a_slash_is_refused_at_the_old_address(): void
    {
        $this->actingAsAdmin();

        Livewire::test(RedirectRulesPage::class)
            ->callTableAction('create', null, ['source_url' => 'old-page', 'outcome' => 'gone', 'status_code' => 410])
            ->assertHasTableActionErrors(['source_url']);

        expect(RedirectRule::query()->count())->toBe(0);
    }

    public function test_an_old_address_that_has_a_redirect_already_is_refused_when_adding_and_when_editing(): void
    {
        $this->actingAsAdmin();
        $first = $this->redirect('/first');
        $second = $this->redirect('/second');

        Livewire::test(RedirectRulesPage::class)
            ->callTableAction('create', null, ['source_url' => '/first', 'target_url' => '/elsewhere'])
            ->assertHasTableActionErrors(['source_url']);

        Livewire::test(RedirectRulesPage::class)
            ->callTableAction('edit', $second, ['source_url' => '/first'])
            ->assertHasTableActionErrors(['source_url']);

        // Its own address does not stand in the way of a redirect.
        Livewire::test(RedirectRulesPage::class)
            ->callTableAction('edit', $first, ['target_url' => 'nowhere'])
            ->assertHasTableActionErrors(['target_url'])
            ->assertHasNoTableActionErrors(['source_url']);

        expect($second->refresh()->source_url)->toBe('/second');
    }

    #[DataProvider('unusableTargets')]
    public function test_a_broken_link_is_not_converted_to_a_target_that_cannot_be_used(string $target): void
    {
        $this->actingAsAdmin();
        $brokenLink = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/missing'));

        Livewire::test(NotFoundOpportunitiesPage::class)
            ->callTableAction('convert_to_redirect', $brokenLink, ['target_url' => $target])
            ->assertHasTableActionErrors(['target_url']);

        expect(RedirectRule::query()->count())->toBe(0);
    }

    public function test_the_window_names_what_each_kind_of_redirect_does(): void
    {
        $this->actingAsAdmin();
        $brokenLink = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/missing'));

        Livewire::test(NotFoundOpportunitiesPage::class)
            ->mountTableAction('convert_to_redirect', $brokenLink)
            ->assertMountedActionModalSee(['Permanent (301)', 'Temporary (302)']);
    }

    public function test_the_import_window_says_how_large_a_file_may_be(): void
    {
        $this->actingAsAdmin();

        Livewire::test(RedirectRulesPage::class)
            ->mountTableAction('importRedirectRules')
            ->assertMountedActionModalSee('512 KB');
    }

    public function test_a_broken_link_is_never_offered_itself_as_its_target(): void
    {
        $this->redirect('/old-team', '/team');
        $brokenLink = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/team'));

        BuildNotFoundRedirectSuggestionsAction::run();

        expect($brokenLink->refresh()->suggested_target_url)->toBeNull();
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

    private function redirect(string $sourceUrl, string $targetUrl = '/current'): RedirectRule
    {
        return RedirectRule::query()->create([
            'source_url' => $sourceUrl,
            'source_hash' => hash('sha256', $sourceUrl),
            'target_url' => $targetUrl,
            'target_hash' => hash('sha256', $targetUrl),
            'status_code' => 301,
            'match_type' => 'exact',
            'status' => 'active',
        ]);
    }
}
