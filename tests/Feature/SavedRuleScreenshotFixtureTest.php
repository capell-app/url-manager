<?php

declare(strict_types=1);

use Capell\Tests\Support\ScreenshotManifest;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Auth\GenericUser;

beforeEach(function (): void {
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    $this->beforeApplicationDestroyed(static function () use ($fixture, $path): void {
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
    });
    $this->actingAs(new GenericUser(['id' => 1, 'email' => 'admin@example.com']));
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
});

it('opens a stable saved redirect without relying on unrelated seed rows', function (): void {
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

it('refuses a foreign actor before writing redirect data', function (): void {
    $this->actingAs(new GenericUser(['id' => 2, 'email' => 'customer@example.test']));
    $this->get('/screenshot-fixtures/url-manager/saved-rule')->assertForbidden();
    expect(RedirectRule::query()->count())->toBe(0);
});

it('preserves a same-note occupied redirect instead of replacing its target', function (): void {
    $foreign = UpsertRedirectRuleAction::run(new RedirectRuleData('/screenshot-saved-rule', '/customer-target', notes: 'Screenshot saved redirect.'));
    $before = $foreign->refresh()->getRawOriginal();
    $this->get('/screenshot-fixtures/url-manager/saved-rule')->assertConflict();
    expect($foreign->refresh()->getRawOriginal())->toBe($before);
});

it('preserves an owned saved redirect when its target has changed', function (): void {
    $this->get('/screenshot-fixtures/url-manager/saved-rule')->assertRedirect();
    $rule = RedirectRule::query()->where('source_url', '/screenshot-saved-rule')->sole();
    $rule->update(['target_url' => '/changed-guides']);

    $before = $rule->refresh()->getRawOriginal();
    $this->get('/screenshot-fixtures/url-manager/saved-rule')->assertConflict();
    expect($rule->refresh()->getRawOriginal())->toBe($before);
});
