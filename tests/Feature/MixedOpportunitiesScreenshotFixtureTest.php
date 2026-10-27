<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\PrepareMixedOpportunitiesScreenshotAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Actions\SetNotFoundOpportunityStatusAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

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

it('records Open, Ignored and Converted opportunities through the real 404 capture and actions', function (): void {
    $customer = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData('/customer-missing-page'));

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect('/admin/url-manager/not-found-opportunities');

    $open = NotFoundOpportunity::query()->where('source_url', '/screenshot-moved-faq')->sole();
    $ignored = NotFoundOpportunity::query()->where('source_url', '/screenshot-press-kit')->sole();
    $converted = NotFoundOpportunity::query()->where('source_url', '/screenshot-pricing')->sole();

    expect($open->status)->toBe(NotFoundOpportunityStatus::Open)
        ->and($open->hit_count)->toBe(4)
        ->and($open->last_referrer_url)->toBe('https://acme.example/help')
        ->and($ignored->status)->toBe(NotFoundOpportunityStatus::Ignored)
        ->and($ignored->hit_count)->toBe(2)
        ->and($ignored->last_referrer_url)->toBe('https://news.example/launch')
        ->and($converted->status)->toBe(NotFoundOpportunityStatus::Converted)
        ->and($converted->hit_count)->toBe(3)
        ->and($converted->last_referrer_url)->toBeNull()
        ->and($converted->redirectRule?->target_url)->toBe('/pricing')
        ->and(RedirectRule::query()->count())->toBe(1)
        ->and($customer->fresh()?->hit_count)->toBe(1)
        ->and(NotFoundOpportunity::query()->count())->toBe(4);
});

it('replays without recording another hit or rewriting any row', function (): void {
    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();
    $before = NotFoundOpportunity::query()->orderBy('id')->get()->map->getAttributes()->all();

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();

    expect(NotFoundOpportunity::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($before)
        ->and(RedirectRule::query()->count())->toBe(1);
});

it('refuses a foreign opportunity at one of its sources without touching anything', function (): void {
    $foreign = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData('/screenshot-press-kit'));

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertConflict();

    expect($foreign->fresh()?->hit_count)->toBe(1)
        ->and($foreign->fresh()?->status)->toBe(NotFoundOpportunityStatus::Open)
        ->and(NotFoundOpportunity::query()->count())->toBe(1)
        ->and(RedirectRule::query()->count())->toBe(0);
});

it('refuses a prepared opportunity that was changed after preparation', function (): void {
    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();
    $open = NotFoundOpportunity::query()->where('source_url', '/screenshot-moved-faq')->sole();
    SetNotFoundOpportunityStatusAction::run($open, NotFoundOpportunityStatus::Ignored);

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertConflict();

    expect($open->fresh()?->status)->toBe(NotFoundOpportunityStatus::Ignored);
});

it('resumes a run that stopped after recording hits and before applying the status', function (): void {
    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();
    $ignored = NotFoundOpportunity::query()->where('source_url', '/screenshot-press-kit')->sole();
    $ignored->forceFill(['status' => NotFoundOpportunityStatus::Open])->save();

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();

    expect($ignored->fresh()?->status)->toBe(NotFoundOpportunityStatus::Ignored)
        ->and($ignored->fresh()?->hit_count)->toBe(2);
});

it('resumes a run that stopped part way through recording hits by recording only the missing ones', function (): void {
    foreach ([['/screenshot-moved-faq', 'https://acme.example/help?utm_source=newsletter', 1], ['/screenshot-pricing', null, 2]] as [$source, $referer, $hits]) {
        for ($hit = 0; $hit < $hits; $hit++) {
            (new RecordNotFoundOpportunityMiddleware)->handle(
                Request::create($source, server: $referer === null ? [] : ['HTTP_REFERER' => $referer]),
                static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
            );
        }
    }

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();

    expect(NotFoundOpportunity::query()->where('source_url', '/screenshot-moved-faq')->sole()->hit_count)->toBe(4)
        ->and(NotFoundOpportunity::query()->where('source_url', '/screenshot-pricing')->sole()->status)->toBe(NotFoundOpportunityStatus::Converted)
        ->and(NotFoundOpportunity::query()->where('source_url', '/screenshot-pricing')->sole()->hit_count)->toBe(3)
        ->and(NotFoundOpportunity::query()->where('source_url', '/screenshot-press-kit')->sole()->status)->toBe(NotFoundOpportunityStatus::Ignored);
});

it('refuses a partial record whose referrer is not the fixture referrer and writes nothing', function (): void {
    (new RecordNotFoundOpportunityMiddleware)->handle(
        Request::create('/screenshot-moved-faq', server: ['HTTP_REFERER' => 'https://customer.example/page']),
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertConflict();

    expect(NotFoundOpportunity::query()->count())->toBe(1)
        ->and(NotFoundOpportunity::query()->sole()->hit_count)->toBe(1);
});

it('never overwrites a foreign redirect at the converted source when the opportunity already exists', function (): void {
    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();
    $opportunity = NotFoundOpportunity::query()->where('source_url', '/screenshot-pricing')->sole();
    $rule = $opportunity->redirectRule;
    assert($rule instanceof RedirectRule);
    // Undo the conversion, then let a foreign redirect take the source.
    $opportunity->forceFill(['status' => NotFoundOpportunityStatus::Open, 'redirect_rule_id' => null, 'suggested_target_url' => null])->save();
    $rule->forceFill(['target_url' => '/customer-target'])->save();

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertConflict();

    expect($rule->fresh()?->target_url)->toBe('/customer-target')
        ->and($opportunity->fresh()?->status)->toBe(NotFoundOpportunityStatus::Open);
});

it('resumes a conversion that stopped after the fixture rule was created and before the opportunity was updated', function (): void {
    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();
    $opportunity = NotFoundOpportunity::query()->where('source_url', '/screenshot-pricing')->sole();
    $opportunity->forceFill(['status' => NotFoundOpportunityStatus::Open, 'redirect_rule_id' => null, 'suggested_target_url' => null])->save();

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();

    expect($opportunity->fresh()?->status)->toBe(NotFoundOpportunityStatus::Converted)
        ->and($opportunity->fresh()?->redirect_rule_id)->not->toBeNull()
        ->and(RedirectRule::query()->count())->toBe(1);
});

it('refuses a foreign or customised rule at the converted source however the opportunity looks', function (array $changes): void {
    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertRedirect();
    $opportunity = NotFoundOpportunity::query()->where('source_url', '/screenshot-pricing')->sole();
    $opportunity->forceFill(['status' => NotFoundOpportunityStatus::Open, 'redirect_rule_id' => null, 'suggested_target_url' => null])->save();
    $rule = RedirectRule::query()->sole();
    $rule->forceFill($changes)->save();
    $before = $rule->fresh()?->getAttributes();

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertConflict();

    expect($rule->fresh()?->getAttributes())->toBe($before)
        ->and($opportunity->fresh()?->status)->toBe(NotFoundOpportunityStatus::Open);
})->with([
    'disabled' => [['status' => RedirectRuleStatus::Inactive]],
    'priority' => [['priority' => 5]],
    'query not preserved' => [['preserve_query' => false]],
    'notes' => [['notes' => 'customer note']],
    'other status code' => [['status_code' => 302]],
    'other target' => [['target_url' => '/customer-target']],
]);

it('refuses a foreign rule together with missing hits and records nothing', function (): void {
    (new RecordNotFoundOpportunityMiddleware)->handle(
        Request::create('/screenshot-pricing'),
        static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
    );
    $foreign = UpsertRedirectRuleAction::run(new RedirectRuleData('/screenshot-pricing', '/customer-target'));

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertConflict();

    expect(NotFoundOpportunity::query()->count())->toBe(1)
        ->and(NotFoundOpportunity::query()->sole()->hit_count)->toBe(1)
        ->and($foreign->fresh()?->target_url)->toBe('/customer-target');
});

it('refuses an existing redirect at the converted source before creating any record', function (): void {
    $foreign = UpsertRedirectRuleAction::run(new RedirectRuleData('/screenshot-pricing', '/customer-target'));

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertConflict();

    expect(NotFoundOpportunity::query()->count())->toBe(0)
        ->and($foreign->fresh()?->target_url)->toBe('/customer-target');
});

it('rejects a foreign actor before creating any state', function (): void {
    $this->actingAs(new GenericUser(['id' => 2, 'email' => 'customer@example.test']));

    $this->get('/screenshot-fixtures/url-manager/mixed-opportunities')->assertForbidden();

    expect(NotFoundOpportunity::query()->count())->toBe(0);
});

it('defines distinct sources and hit counts so the queue order is deterministic', function (): void {
    $definitions = PrepareMixedOpportunitiesScreenshotAction::definitions();

    expect(collect($definitions)->pluck('source')->unique())->toHaveCount(3)
        ->and(collect($definitions)->pluck('hits')->unique())->toHaveCount(3);
});
