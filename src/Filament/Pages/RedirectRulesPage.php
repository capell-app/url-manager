<?php

declare(strict_types=1);

namespace Capell\UrlManager\Filament\Pages;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\UrlManager\Actions\ApplyRedirectImportPlanAction;
use Capell\UrlManager\Actions\BuildRedirectImportPayloadDigestAction;
use Capell\UrlManager\Actions\BuildRedirectImportPlanAction;
use Capell\UrlManager\Actions\ParseRedirectRulesCsvAction;
use Capell\UrlManager\Actions\RetryRedirectImportCacheInvalidationAction;
use Capell\UrlManager\Data\RedirectImportPlanData;
use Capell\UrlManager\Data\RedirectImportReceiptData;
use Capell\UrlManager\Data\RedirectImportSourceData;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Filament\Pages\Tables\RedirectRulesTable;
use Capell\UrlManager\Support\UrlManagerAbility;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Override;

final class RedirectRulesPage extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;

    /**
     * Where the reviewed import waits on the server. The browser sends what a page holds with every click, and with
     * some two thousand redirects that is more than is accepted.
     */
    #[Locked]
    public ?string $redirectImportReview = null;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $redirectImportReceipt = null;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static ?int $navigationSort = 30;

    protected string $view = 'capell-admin::components.pages.table';

    protected static ?string $slug = 'url-manager/redirects';

    public static function table(Table $table): Table
    {
        return RedirectRulesTable::configure($table);
    }

    #[Override]
    public static function canAccess(): bool
    {
        return self::canViewRedirectRules();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-url-manager::generic.redirects');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    public static function canManageRedirectRules(): bool
    {
        return UrlManagerAbility::allows(UrlManagerPermission::ManageRedirectRules);
    }

    public function reviewImport(string $csv): void
    {
        abort_unless(self::canManageRedirectRules(), 403);
        $this->redirectImportReview = null;
        $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData(ParseRedirectRulesCsvAction::run($csv)));
        $review = (string) Str::uuid();
        Cache::put($this->reviewKey($review), $plan->toArray(), now()->addHours(2));
        $this->redirectImportReview = $review;
    }

    public function importReview(): ?RedirectImportPlanData
    {
        $review = $this->redirectImportReview === null ? null : Cache::get($this->reviewKey($this->redirectImportReview));

        return is_array($review) ? RedirectImportPlanData::from($review) : null;
    }

    public function assertImportReady(): RedirectImportPlanData
    {
        abort_unless(self::canManageRedirectRules(), 403);
        $plan = $this->importReview();

        if (! $plan instanceof RedirectImportPlanData || $plan->totalRows === 0 || $plan->invalidRowNumbers !== []) {
            Notification::make()->warning()->title(__('capell-url-manager::validation.import_review_required'))->send();
            throw ValidationException::withMessages(['import_review' => __('capell-url-manager::validation.import_review_required')]);
        }

        return $plan;
    }

    public function applyImport(string $csv): RedirectImportReceiptData
    {
        $plan = $this->assertImportReady();

        try {
            if (! hash_equals($plan->sourceDigest, BuildRedirectImportPayloadDigestAction::run(ParseRedirectRulesCsvAction::run($csv)))) {
                throw new InvalidArgumentException((string) __('capell-url-manager::validation.import_source_digest_mismatch'));
            }

            $receipt = ApplyRedirectImportPlanAction::run($plan);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->redirectImportReview = null;
            Notification::make()->warning()->title($invalidArgumentException->getMessage())
                ->body((string) __('capell-url-manager::generic.import_review_again'))->send();
            throw ValidationException::withMessages(['import_review' => $invalidArgumentException->getMessage()]);
        }

        $this->redirectImportReview = null;
        $this->redirectImportReceipt = $receipt->toArray();

        return $receipt;
    }

    public function retryImportCacheInvalidation(): void
    {
        abort_unless(self::canManageRedirectRules(), 403);

        if ($this->redirectImportReceipt !== null) {
            $this->redirectImportReceipt = RetryRedirectImportCacheInvalidationAction::run(
                RedirectImportReceiptData::from($this->redirectImportReceipt),
            )->toArray();
        }
    }

    #[Override]
    public function getTitle(): string
    {
        return __('capell-url-manager::generic.redirects');
    }

    #[Override]
    public function getSubheading(): string
    {
        return __('capell-url-manager::generic.redirects_description');
    }

    private static function canViewRedirectRules(): bool
    {
        if (UrlManagerAbility::allows(UrlManagerPermission::ViewRedirectRulesPage)) {
            return true;
        }

        return self::canManageRedirectRules();
    }

    private function reviewKey(string $review): string
    {
        return 'capell-url-manager.redirect-import-review:' . $review;
    }
}
