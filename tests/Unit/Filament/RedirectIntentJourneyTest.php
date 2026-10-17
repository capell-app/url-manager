<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\BindRedirectRulesCsvUploadAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectOutcome;
use Capell\UrlManager\Enums\RedirectStatusCode;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Filament\Pages\Schemas\RedirectRuleForm;
use Capell\UrlManager\Models\RedirectRule;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

it('retries pending import cache invalidation without writing the rules again', function (): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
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
    expect($page->applyImport($csv)->runtimeCacheInvalidationPending)->toBeTrue();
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
