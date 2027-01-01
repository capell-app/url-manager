<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\BindRedirectRulesCsvUploadAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectOutcome;
use Capell\UrlManager\Enums\RedirectStatusCode;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Filament\Pages\NotFoundOpportunitiesPage;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Filament\Pages\Schemas\RedirectRuleForm;
use Capell\UrlManager\Models\RedirectRule;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once dirname(__DIR__, 2) . '/Helpers.php';

it('maps ordinary outcomes to established status defaults', function (RedirectOutcome $outcome, int $status): void {
    expect($outcome->defaultStatusCode())->toBe($status)
        ->and(RedirectOutcome::forStatusCode($status))->toBe($outcome);
})->with([
    [RedirectOutcome::PermanentMove, 301],
    [RedirectOutcome::TemporaryMove, 302],
    [RedirectOutcome::Gone, 410],
]);

it('hydrates the intent without changing an existing exact response code', function (int $status): void {
    $page = resolve(RedirectRulesPage::class);
    $page->mountedActions = [['name' => 'edit', 'data' => []]];

    $schema = RedirectRuleForm::configure(Schema::make($page)->statePath('mountedActions.0.data'));
    $schema->fill(['source_url' => '/old', 'target_url' => '/new', 'status_code' => $status]);

    $state = $schema->getRawState();
    $code = collect($schema->getFlatComponents(withHidden: true))
        ->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'status_code');
    throw_unless($code instanceof Select, RuntimeException::class, 'Expected the exact response code control.');

    expect($code->getState())->toBe(RedirectStatusCode::from($status))
        ->and(data_get($state, 'outcome'))->toBe(RedirectOutcome::forStatusCode($status)->value);
})->with([301, 302, 307, 308, 410]);

it('keeps just route outcome and activity columns in the default view', function (): void {
    $table = RedirectRulesPage::table(Table::make(resolve(RedirectRulesPage::class)));
    $visible = array_keys(array_filter($table->getColumns(), fn (Column $column): bool => ! $column->isToggledHiddenByDefault()));

    expect($visible)->toBe(['source_url', 'status_code', 'hit_count']);
});

it('updates destination requirements when the editor changes intent or exact code', function (): void {
    $page = resolve(RedirectRulesPage::class);
    $page->mountedActions = [['name' => 'create', 'data' => []]];

    $schema = RedirectRuleForm::configure(Schema::make($page)->statePath('mountedActions.0.data'));
    $schema->fill();

    $fields = collect($schema->getFlatComponents(withHidden: true));
    $outcome = $fields->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'outcome');
    $code = $fields->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'status_code');
    $target = $fields->first(fn ($field): bool => $field instanceof TextInput && $field->getName() === 'target_url');
    $advanced = $fields->first(fn ($field): bool => $field instanceof Section);

    throw_unless($outcome instanceof Select && $code instanceof Select && $target instanceof TextInput && $advanced instanceof Section, RuntimeException::class, 'Expected the redirect intent and advanced controls.');

    expect($advanced->isCollapsed())->toBeTrue()
        ->and($target->isRequired())->toBeTrue();
    $outcome->state('gone')->callAfterStateUpdated();
    expect($code->getState())->toBe(RedirectStatusCode::Gone)
        ->and($target->isRequired())->toBeFalse()
        ->and($target->isHidden())->toBeTrue();
    $outcome->state('temporary_move')->callAfterStateUpdated();
    expect($code->getState())->toBe(RedirectStatusCode::Found)
        ->and($target->isRequired())->toBeTrue()
        ->and($target->isHidden())->toBeFalse();
    $code->state(308)->callAfterStateUpdated();
    expect($outcome->getState())->toBe(RedirectOutcome::PermanentMove)
        ->and($code->getState())->toBe(RedirectStatusCode::PermanentRedirect);
});

it('requires a review before applying and applies the retained typed plan only once', function (): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    $page = resolve(RedirectRulesPage::class);
    $csv = "source_url,target_url,status_code,site_id,language_id\n/old,/new,307,1,1\n";

    expect(fn () => $page->applyImport($csv))->toThrow(ValidationException::class);
    $page->reviewImport($csv);
    $digest = $page->importReview()?->planDigest;
    expect(RedirectRule::query()->count())->toBe(0);
    $receipt = $page->applyImport($csv);

    expect($receipt->planDigest)->toBe($digest)
        ->and($receipt->created)->toBe(1)
        ->and(RedirectRule::query()->first())->status_code->toBe(307)
        ->and($page->importReview())->toBeNull()
        ->and(fn () => $page->applyImport($csv))->toThrow(ValidationException::class);
});

it('invalidates a reviewed upload when its contents change', function (): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    $page = resolve(RedirectRulesPage::class);
    $page->reviewImport("source_url,target_url\n/old,/reviewed\n");

    expect(fn () => $page->applyImport("source_url,target_url\n/old,/changed\n"))->toThrow(ValidationException::class)
        ->and($page->importReview())->toBeNull()
        ->and(RedirectRule::query()->count())->toBe(0);
});

it('invalidates review when a competing rule changes before apply', function (): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    $page = resolve(RedirectRulesPage::class);
    $csv = "source_url,target_url\n/old,/reviewed\n";
    $page->reviewImport($csv);
    UpsertRedirectRuleAction::run(new RedirectRuleData('/old', '/competing'));

    expect(fn () => $page->applyImport($csv))->toThrow(ValidationException::class)
        ->and($page->importReview())->toBeNull()
        ->and(RedirectRule::query()->first())->target_url->toBe('/competing');
});

it('blocks invalid rows until a corrected CSV has been reviewed', function (): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    $page = resolve(RedirectRulesPage::class);
    $csv = "source_url,target_url\n/valid,/target\n/self,/self\n";
    $page->reviewImport($csv);

    expect($page->importReview()?->invalidRowNumbers)->toBe([2])
        ->and(fn () => $page->applyImport($csv))->toThrow(ValidationException::class)
        ->and(RedirectRule::query()->count())->toBe(0);

    $corrected = "source_url,target_url\n/valid,/target\n/self,/resolved\n";
    $page->reviewImport($corrected);
    expect($page->applyImport($corrected)->created)->toBe(2);
});

it('rechecks manage permission at every import operation', function (): void {
    $allowed = true;
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static function (?object $user = null) use (&$allowed): bool {
        return $allowed;
    });
    $page = resolve(RedirectRulesPage::class);
    $csv = "source_url,target_url\n/old,/new\n";
    $page->reviewImport($csv);
    $allowed = false;

    foreach ([fn () => $page->reviewImport($csv), fn () => $page->applyImport($csv), $page->retryImportCacheInvalidation(...)] as $operation) {
        expect($operation)->toThrow(HttpException::class);
    }

    expect(RedirectRule::query()->count())->toBe(0);
});

it('preserves the existing site and language scope when editing a redirect', function (): void {
    $rule = UpsertRedirectRuleAction::run(new RedirectRuleData('/scoped', '/old-target', siteId: 10, languageId: 20));
    $table = RedirectRulesPage::table(Table::make(resolve(RedirectRulesPage::class)));
    $edit = $table->getAction('edit');
    throw_unless($edit instanceof EditAction, RuntimeException::class);
    $edit->process(null, ['record' => $rule, 'data' => ['source_url' => '/scoped', 'target_url' => '/new-target']]);

    expect($rule->refresh())->site_id->toBe(10)
        ->language_id->toBe(20)
        ->target_url->toBe('/new-target');
});

it('reviews staged and temporary uploads through the import wizard before allowing apply', function (bool $temporary): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    Storage::fake('local');
    $path = BindRedirectRulesCsvUploadAction::STAGING_DIRECTORY . '/journey.csv';
    $csv = "source_url,target_url\n/uploaded,/destination\n";
    Storage::disk('local')->put($path, $csv);
    $page = resolve(RedirectRulesPage::class);
    $page->mountedActions = [['name' => 'importRedirectRules', 'data' => []]];

    $table = RedirectRulesPage::table(Table::make($page));
    $import = $table->getAction('importRedirectRules');
    throw_unless($import instanceof Action, RuntimeException::class);
    $schema = $import->getSchema(Schema::make($page)->statePath('mountedActions.0.data'));
    throw_unless($schema instanceof Schema, RuntimeException::class);
    $schema->fill(['csv' => [$path], 'csv_contents' => '']);
    $wizard = $schema->getComponents()[0];
    throw_unless($wizard instanceof Wizard, RuntimeException::class);
    $stepSchema = $wizard->getChildSchema();
    throw_unless($stepSchema instanceof Schema, RuntimeException::class);
    $steps = $stepSchema->getComponents();
    $upload = $steps[0];
    $review = $steps[1];
    throw_unless($upload instanceof Step && $review instanceof Step, RuntimeException::class);
    if ($temporary) {
        Storage::disk('local')->put('livewire-tmp/journey.csv', $csv);
        $uploadSchema = $upload->getChildSchema();
        throw_unless($uploadSchema instanceof Schema, RuntimeException::class);
        $file = $uploadSchema->getComponents()[0];
        throw_unless($file instanceof FileUpload, RuntimeException::class);
        $file->rawState(['upload' => new TemporaryUploadedFile('journey.csv', 'local')]);
    }

    $upload->callAfterValidation();
    $review->callAfterValidation();

    expect($page->importReview()?->totalRows)->toBe(1)
        ->and(data_get($schema->getRawState(), 'csv_contents'))->toBe($csv)
        ->and(RedirectRule::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($temporary ? 'livewire-tmp/journey.csv' : $path))->toBeFalse();
    expect($page->applyImport($csv)->created)->toBe(1);
})->with([false, true]);

it('says that a broken link has its redirect', function (): void {
    app()->singleton(NotificationMailbox::class);
    Gate::define(UrlManagerPermission::ManageNotFoundOpportunities->value, static fn (?object $user = null): bool => true);
    $brokenLink = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/missing', siteId: 1));
    $convert = NotFoundOpportunitiesPage::table(Table::make(resolve(NotFoundOpportunitiesPage::class)))->getAction('convert_to_redirect');
    throw_unless($convert instanceof Action, RuntimeException::class);

    auth()->setUser(urlManagerActor());
    $convert->record($brokenLink)->call(['data' => ['target_url' => '/about-us', 'status_code' => 302]]);

    Notification::assertNotified('Redirect created');
    expect(RedirectRule::query()->sole()->only(['source_url', 'target_url', 'status_code']))
        ->toBe(['source_url' => '/missing', 'target_url' => '/about-us', 'status_code' => 302]);
});

it('retries pending import cache invalidation without writing the rules again', function (): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    app()->singleton(NotificationMailbox::class);
    $fail = true;
    Event::listen(KeyWritten::class, static function (KeyWritten $event) use (&$fail): void {
        if ($fail && $event->key === 'capell-url-manager.redirects.runtime-cache-version') {
            $fail = false;
            throw new RuntimeException('Cache refresh failed.');
        }
    });
    $page = resolve(RedirectRulesPage::class);
    $csv = "source_url,target_url\n/cache-retry,/destination\n";
    $page->reviewImport($csv);
    $table = RedirectRulesPage::table(Table::make($page));
    $import = $table->getAction('importRedirectRules');
    $retry = $table->getAction('retryImportCacheInvalidation');
    throw_unless($import instanceof Action && $retry instanceof Action, RuntimeException::class);
    expect($retry->isVisible())->toBeFalse();
    $import->call(['data' => ['csv_contents' => $csv]]);
    Notification::assertNotified(Notification::make()
        ->title('1 redirects imported. 0 rows skipped.')
        ->body('The redirects were saved, but the cache could not be refreshed. Select Retry cache refresh to update the site.')
        ->warning());
    $retry = RedirectRulesPage::table(Table::make($page))->getAction('retryImportCacheInvalidation');
    throw_unless($retry instanceof Action, RuntimeException::class);
    expect(data_get($page->redirectImportReceipt, 'runtimeCacheInvalidationPending'))->toBeTrue()
        ->and($retry->isVisible())->toBeTrue()
        ->and($retry->getLabel())->toBe('Retry cache refresh');
    $before = RedirectRule::query()->first()?->getAttributes();
    $page->retryImportCacheInvalidation();

    expect(data_get($page->redirectImportReceipt, 'runtimeCacheInvalidationPending'))->toBeFalse()
        ->and(RedirectRule::query()->count())->toBe(1)
        ->and(RedirectRule::query()->first()?->getAttributes())->toBe($before);
});

it('does not issue per-row queries for the default table descriptions', function (): void {
    foreach (range(1, 5) as $index) {
        UpsertRedirectRuleAction::run(new RedirectRuleData('/source-' . $index, '/destination-' . $index));
    }

    $page = resolve(RedirectRulesPage::class);
    $page->bootedInteractsWithTable();

    $table = $page->getTable();
    $query = $table->getQuery();
    throw_unless($query instanceof Builder, RuntimeException::class);
    DB::enableQueryLog();
    try {
        $records = $query->limit(25)->get();
        foreach ($records as $record) {
            foreach (['source_url', 'status_code', 'hit_count'] as $name) {
                $column = $table->getColumn($name);
                throw_unless($column instanceof TextColumn, RuntimeException::class);
                $column->record($record);
                $column->getState();
                $column->getDescriptionBelow();
            }
        }

        expect(DB::getQueryLog())->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
    }
});

it('pluralises each import summary count in the review and apply steps', function (int $creates, int $updates, int $attention, string $expected): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    $page = resolve(RedirectRulesPage::class);
    $page->mountedActions = [['name' => 'importRedirectRules', 'data' => []]];

    $csv = "source_url,target_url\n";

    for ($index = 0; $index < $creates; $index++) {
        $csv .= "/create-{$index},/destination\n";
    }

    for ($index = 0; $index < $updates; $index++) {
        UpsertRedirectRuleAction::run(new RedirectRuleData(sourceUrl: "/update-{$index}", targetUrl: '/previous'));
        $csv .= "/update-{$index},/destination\n";
    }

    for ($index = 0; $index < $attention; $index++) {
        $csv .= "/invalid-{$index},\n";
    }

    if ($creates + $updates + $attention > 0) {
        $page->reviewImport($csv);
    }

    $table = RedirectRulesPage::table(Table::make($page));
    $import = $table->getAction('importRedirectRules');
    throw_unless($import instanceof Action, RuntimeException::class);
    $schema = $import->getSchema(Schema::make($page)->statePath('mountedActions.0.data'));
    throw_unless($schema instanceof Schema, RuntimeException::class);
    $summaries = collect($schema->getFlatComponents(withHidden: true))
        ->filter(fn ($component): bool => $component instanceof TextEntry && in_array($component->getName(), ['import_review', 'apply_summary'], true));

    expect($summaries)->toHaveCount(2);
    foreach ($summaries as $summary) {
        expect($summary->getState())->toBe($expected)
            ->and($summary->toHtml())->toContain($expected);
    }
})->with([
    [0, 0, 0, '0 new redirects, 0 updates, 0 rows needing attention.'],
    [1, 1, 1, '1 new redirect, 1 update, 1 row needing attention.'],
    [2, 2, 2, '2 new redirects, 2 updates, 2 rows needing attention.'],
    [12, 12, 12, '12 new redirects, 12 updates, 12 rows needing attention.'],
    [1, 2, 0, '1 new redirect, 2 updates, 0 rows needing attention.'],
    [0, 1, 2, '0 new redirects, 1 update, 2 rows needing attention.'],
    [2, 0, 1, '2 new redirects, 0 updates, 1 row needing attention.'],
]);

it('explains each redirect choice and displays the actual response code once', function (int $status, bool $changedInAdvanced): void {
    $page = resolve(RedirectRulesPage::class);
    $page->mountedActions = [['name' => 'edit', 'data' => []]];

    $schema = RedirectRuleForm::configure(Schema::make($page)->statePath('mountedActions.0.data'));
    $schema->fill(['source_url' => '/old', 'target_url' => '/new', 'status_code' => $changedInAdvanced ? 301 : $status]);
    if ($changedInAdvanced) {
        $code = collect($schema->getFlatComponents(withHidden: true))
            ->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'status_code');
        throw_unless($code instanceof Select, RuntimeException::class, 'Expected the exact response code control.');
        $code->state($status)->callAfterStateUpdated();
    }

    $outcome = collect($schema->getFlatComponents(withHidden: true))
        ->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'outcome');
    throw_unless($outcome instanceof Select, RuntimeException::class, 'Expected the redirect type selector.');

    $helper = $outcome->getChildComponents('below_content')[0] ?? null;
    throw_unless($helper instanceof Text, RuntimeException::class, 'Expected redirect guidance below the selector.');
    $text = static fn (mixed $value): string => $value instanceof Htmlable ? $value->toHtml() : (is_string($value) ? $value : '');
    $selected = RedirectOutcome::forStatusCode($status);
    $helperKey = 'capell-url-manager::generic.' . $selected->value . '_helper';
    expect($text($outcome->getLabel()))->toBe(__('capell-url-manager::table.outcome'))
        ->and($text($helper->getContent()))->toBe(__($helperKey))->not->toBe($helperKey);

    $selectedLabel = $text($outcome->getOptionLabel());
    expect($selectedLabel)->toContain('(' . $status . ')')
        ->and(substr_count($selectedLabel, '('))->toBe(1);

    foreach (RedirectOutcome::cases() as $choice) {
        $expectedCode = $choice === $selected ? $status : $choice->defaultStatusCode();
        $optionLabel = $outcome->getOptions()[$choice->value];
        throw_unless(is_string($optionLabel), RuntimeException::class, 'Expected a translated redirect option label.');
        expect($optionLabel)->toBe($choice->getLabel($expectedCode))
            ->toContain('(' . $expectedCode . ')')
            ->and(substr_count($optionLabel, '('))->toBe(1);
    }

    $table = RedirectRulesPage::table(Table::make($page));
    $column = $table->getColumn('status_code');
    throw_unless($column instanceof TextColumn, RuntimeException::class, 'Expected the redirect type column.');
    $label = $column->record(new RedirectRule(['status_code' => $status]))->formatState($status);
    $label = $text($label);
    expect($label)->toContain('(' . $status . ')')
        ->and(substr_count($label, '('))->toBe(1);
})->with([301, 302, 307, 308, 410])->with([false, true]);
