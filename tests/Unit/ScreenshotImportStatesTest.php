<?php

declare(strict_types=1);

use Capell\Tests\Support\ScreenshotManifest;
use Capell\UrlManager\Actions\BuildRedirectImportPlanAction;
use Capell\UrlManager\Actions\ParseRedirectRulesCsvAction;
use Capell\UrlManager\Data\RedirectImportSourceData;

it('reviews the declared screenshot CSV as valid mappings or real conflicts', function (string $id, bool $valid): void {
    $entry = ScreenshotManifest::entry(__DIR__ . '/../../docs/screenshots.json', $id);
    $interactions = $entry['beforeWait'] ?? null;
    throw_unless(is_array($interactions), RuntimeException::class, 'The import capture must prepare its wizard.');
    $csv = null;
    foreach ($interactions as $interaction) {
        if (is_array($interaction) && ($interaction['type'] ?? null) === 'fill') {
            $csv = $interaction['value'] ?? null;
        }
    }
    throw_unless(is_string($csv), RuntimeException::class, 'The import capture must fill the real CSV field.');
    $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData(ParseRedirectRulesCsvAction::run($csv)));

    expect($plan->totalRows)->toBe($valid ? 3 : 2)
        ->and($plan->invalidRowNumbers === [])->toBe($valid);
})->with([
    ['installed-csv-preview', true],
    ['installed-csv-import', true],
    ['installed-conflict-rejected', false],
]);
