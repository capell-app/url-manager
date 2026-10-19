<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\ConvertNotFoundOpportunityToRedirectAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\ConvertNotFoundOpportunityData;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Models\NotFoundOpportunity;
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

it('prepares only an Open opportunity and preserves it without manufacturing a conversion', function (): void {
    $other = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData('/customer-missing-page'));
    $this->get('/screenshot-fixtures/url-manager/open-opportunity')->assertRedirect('/admin/url-manager/not-found-opportunities');
    $opportunity = NotFoundOpportunity::query()->where('source_url', '/screenshot-missing-guide')->sole();
    expect($opportunity->status)->toBe(NotFoundOpportunityStatus::Open)
        ->and($opportunity->suggested_target_url)->toBe('/guides')
        ->and($opportunity->redirect_rule_id)->toBeNull()
        ->and($opportunity->hit_count)->toBe(1)
        ->and(RedirectRule::query()->count())->toBe(0);
    $this->get('/screenshot-fixtures/url-manager/open-opportunity')->assertRedirect();
    expect($opportunity->fresh()?->hit_count)->toBe(1)
        ->and($other->fresh()?->status)->toBe(NotFoundOpportunityStatus::Open)
        ->and(NotFoundOpportunity::query()->count())->toBe(2);
});

it('refuses to replace a foreign opportunity or overwrite an existing redirect', function (): void {
    $foreign = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData('/screenshot-missing-guide', suggestedTargetUrl: '/customer-target'));
    $this->get('/screenshot-fixtures/url-manager/open-opportunity')->assertConflict();
    expect($foreign->fresh()?->suggested_target_url)->toBe('/customer-target')
        ->and($foreign->fresh()?->hit_count)->toBe(1);
});

it('refuses a redirect collision before creating the prerequisite record', function (): void {
    $foreign = UpsertRedirectRuleAction::run(new RedirectRuleData('/screenshot-missing-guide', '/customer-target'));
    $this->get('/screenshot-fixtures/url-manager/open-opportunity')->assertConflict();
    expect(NotFoundOpportunity::query()->count())->toBe(0)
        ->and($foreign->fresh()?->target_url)->toBe('/customer-target');
});

it('preserves a completed conversion instead of resetting it to replay the capture', function (): void {
    $this->get('/screenshot-fixtures/url-manager/open-opportunity')->assertRedirect();
    $opportunity = NotFoundOpportunity::query()->where('source_url', '/screenshot-missing-guide')->sole();
    $rule = ConvertNotFoundOpportunityToRedirectAction::run(new ConvertNotFoundOpportunityData($opportunity->id, '/guides'));
    $this->get('/screenshot-fixtures/url-manager/open-opportunity')->assertConflict();
    expect($opportunity->fresh()?->status)->toBe(NotFoundOpportunityStatus::Converted)
        ->and($opportunity->fresh()?->redirect_rule_id)->toBe($rule->id)
        ->and(RedirectRule::query()->count())->toBe(1);
});

it('rejects a foreign actor before creating prerequisite state', function (): void {
    $this->actingAs(new GenericUser(['id' => 2, 'email' => 'customer@example.test']));
    $this->get('/screenshot-fixtures/url-manager/open-opportunity')->assertForbidden();
    expect(NotFoundOpportunity::query()->count())->toBe(0);
});
