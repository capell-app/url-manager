<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\BindRedirectRulesCsvUploadAction;
use Capell\UrlManager\Enums\UrlManagerPermission;
use Capell\UrlManager\Filament\Pages\RedirectRulesPage;
use Capell\UrlManager\Models\RedirectRule;
use Filament\Actions\Action;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Goes from "Upload" to "Review and resolve" in the import window, as an editor does with the Next button.
 *
 * @param  array<string, mixed>  $fields
 */
function urlManagerReviewUpload(RedirectRulesPage $page, array $fields): string
{
    $page->mountedActions = [['name' => 'importRedirectRules', 'data' => []]];
    $import = RedirectRulesPage::table(Table::make($page))->getAction('importRedirectRules');
    throw_unless($import instanceof Action, RuntimeException::class, 'Expected the import window.');
    $schema = $import->getSchema(Schema::make($page)->statePath('mountedActions.0.data'));
    throw_unless($schema instanceof Schema, RuntimeException::class, 'Expected the fields of the import window.');
    $schema->fill($fields);
    $wizard = $schema->getComponents()[0];
    throw_unless($wizard instanceof Wizard, RuntimeException::class, 'Expected the steps of the import window.');
    $upload = $wizard->getChildSchema()?->getComponents()[0];
    throw_unless($upload instanceof Step, RuntimeException::class, 'Expected the upload step.');
    $upload->callAfterValidation();
    $text = data_get($schema->getRawState(), 'csv_contents');

    return is_string($text) ? $text : '';
}

beforeEach(function (): void {
    Gate::define(UrlManagerPermission::ManageRedirectRules->value, static fn (?object $user = null): bool => true);
    Storage::fake('local');
});

it('imports a CSV file as a spreadsheet saves it', function (string $file, string $notes): void {
    $path = BindRedirectRulesCsvUploadAction::STAGING_DIRECTORY . '/from-excel.csv';
    Storage::disk('local')->put($path, $file);
    $page = resolve(RedirectRulesPage::class);

    $page->applyImport(urlManagerReviewUpload($page, ['csv' => [$path], 'csv_contents' => '']));

    $rule = RedirectRule::query()->sole();

    expect($rule->source_url)->toBe('/old')
        ->and($rule->target_url)->toBe('/new')
        ->and($rule->notes)->toBe($notes);
})->with([
    'with the mark Excel puts first' => ["\xEF\xBB\xBFsource_url,target_url,notes\r\n/old,/new,Für später\r\n", 'Für später'],
    'with semicolons, as in Germany' => ["source_url;target_url;notes\r\n/old;/new;Eins, zwei\r\n", 'Eins, zwei'],
    'in the older letters of Windows' => ["source_url;target_url;notes\r\n/old;/new;F\xFCr sp\xE4ter\r\n", 'Für später'],
    'with tabs' => ["source_url\ttarget_url\tnotes\n/old\t/new\tPasted\n", 'Pasted'],
]);

it('says what is missing when the editor goes on without a file or text', function (): void {
    $page = resolve(RedirectRulesPage::class);

    try {
        urlManagerReviewUpload($page, ['csv' => [], 'csv_contents' => '']);
        $errors = [];
    } catch (ValidationException $validationException) {
        $errors = $validationException->errors();
    }

    expect(array_keys($errors))->toContain('mountedActions.0.data.csv_contents')
        ->and($page->importReview())->toBeNull();
});
