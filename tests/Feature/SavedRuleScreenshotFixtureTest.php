<?php

declare(strict_types=1);

use Capell\Tests\Support\ScreenshotManifest;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Auth\GenericUser;

it('opens a stable saved redirect without relying on unrelated seed rows', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    $this->beforeApplicationDestroyed(static function () use ($fixture, $path): void {
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
    });
    $routes = __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    if (is_file($routes)) {
        require $routes;
    }
    $url = ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', 'installed-rule-created');
    $this->get($url)
        ->assertRedirect('/admin/url-manager/redirects');
    $rule = RedirectRule::query()->where('source_url', '/screenshot-saved-rule')->sole();
    expect($rule->target_url)->toBe('/guides')->and($rule->status_code)->toBe(301);
    $entry = ScreenshotManifest::entry(__DIR__ . '/../../docs/screenshots.json', 'installed-rule-created');
    $interactions = $entry['beforeWait'] ?? null;
    throw_unless(is_array($interactions), RuntimeException::class, 'The saved rule capture must find its owned row before opening it.');
    $search = null;
    $editSelector = null;
    foreach ($interactions as $interaction) {
        if (! is_array($interaction)) {
            continue;
        }
        if (($interaction['type'] ?? null) === 'fill' && ($interaction['selector'] ?? null) === '.fi-ta-search-field input') {
            $search = $interaction['value'] ?? null;
        }
        if (($interaction['type'] ?? null) === 'click') {
            $editSelector = $interaction['selector'] ?? null;
        }
    }
    expect($search)->toBe($rule->source_url)->and($editSelector)->toBeString()->toContain($rule->source_url);
    $this->get($url)->assertRedirect();
    expect(RedirectRule::query()->where('source_url', '/screenshot-saved-rule')->sole()->id)->toBe($rule->id);
});
