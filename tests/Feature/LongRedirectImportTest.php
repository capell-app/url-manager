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
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Override;

final class LongRedirectImportTest extends AbstractTestCase
{
    use CreatesAdminUser;

    public function test_the_review_of_a_long_list_is_not_sent_along_with_the_next_click(): void
    {
        $this->actingAsAdmin();
        $limit = config('livewire.payload.max_size');
        $this->assertIsInt($limit);
        $csv = "source_url,target_url,status_code,match_type,status,priority,preserve_query,notes\n";

        foreach (range(1, 100) as $number) {
            $csv .= sprintf("/shop/old-product-%d,/products/product-%d,301,exact,active,0,true,From the old shop\n", $number, $number);
        }

        $page = Livewire::test(RedirectRulesPage::class);
        $before = $this->sentWithTheNextClick($page);
        $page->call('reviewImport', $csv)->assertSuccessful();

        // A site accepts one request of this size. Fifty times as many redirects, the most a file holds, must fit.
        $this->assertLessThan($limit, ($this->sentWithTheNextClick($page) - $before) * 50);

        $reviewed = $page->instance();
        $this->assertInstanceOf(RedirectRulesPage::class, $reviewed);
        $this->assertSame(100, $reviewed->importReview()?->totalRows);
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

    private function sentWithTheNextClick(Testable $page): int
    {
        return strlen((string) json_encode(json_encode($page->__get('snapshot'))));
    }
}
