<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\RecordRedirectHitAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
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
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    $this->actingAs(new GenericUser(['id' => 1, 'email' => 'admin@example.com']));
});

it('prepares three real redirect kinds without fabricating observed traffic or resetting hits', function (): void {
    $foreign = UpsertRedirectRuleAction::run(new RedirectRuleData('/customer-rule', '/guides'));
    $this->get('/screenshot-fixtures/url-manager/health-records')->assertRedirect('/admin/url-manager/redirects');

    $rules = RedirectRule::query()->where('notes', 'Screenshot redirect health.')->orderBy('status_code')->get();
    expect($rules->pluck('status_code')->all())->toBe([301, 308, 410])
        ->and($rules->pluck('match_type')->all())->toBe([RedirectMatchType::Exact, RedirectMatchType::Prefix, RedirectMatchType::Exact])
        ->and($rules->sum('hit_count'))->toBe(0);
    $exact = $rules->firstOrFail();
    RecordRedirectHitAction::run($exact, '/screenshot-health/exact');

    $this->get('/screenshot-fixtures/url-manager/health-records')->assertRedirect();
    expect(RedirectRule::query()->count())->toBe(4)
        ->and($exact->fresh()?->hit_count)->toBe(1)
        ->and($foreign->fresh()?->target_url)->toBe('/guides');
});

it('refuses an unmarked source collision before creating any health rules', function (): void {
    $foreign = UpsertRedirectRuleAction::run(new RedirectRuleData('/screenshot-health/prefix', '/customer-destination'));
    $this->get('/screenshot-fixtures/url-manager/health-records')->assertConflict();
    expect(RedirectRule::query()->count())->toBe(1)
        ->and($foreign->fresh()?->target_url)->toBe('/customer-destination');
});

it('refuses a foreign authenticated actor and a non-disposable application', function (): void {
    $this->actingAs(new GenericUser(['id' => 2, 'email' => 'customer@example.test']));
    $this->get('/screenshot-fixtures/url-manager/health-records')->assertForbidden();
    $this->actingAs(new GenericUser(['id' => 1, 'email' => 'admin@example.com']));
    putenv('CAPELL_SCREENSHOT_APP_PATH=/');
    $this->get('/screenshot-fixtures/url-manager/health-records')->assertForbidden();
    expect(RedirectRule::query()->count())->toBe(0);
});
