<?php

declare(strict_types=1);

use Capell\Core\Support\Permissions\SiteAccess;
use Capell\UrlManager\Actions\BuildNotFoundRedirectSuggestionsAction;
use Capell\UrlManager\Actions\ConvertNotFoundOpportunityToRedirectAction;
use Capell\UrlManager\Actions\ImportSeoSuiteBrokenLinksAction;
use Capell\UrlManager\Actions\NormalizeReferrerUrlAction;
use Capell\UrlManager\Actions\RecordNotFoundOpportunityAction;
use Capell\UrlManager\Actions\SetNotFoundOpportunityStatusAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\ConvertNotFoundOpportunityData;
use Capell\UrlManager\Data\NotFoundOpportunityData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once dirname(__DIR__, 2) . '/Helpers.php';

it('records repeat 404 opportunities against the same normalized source', function (): void {
    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/gone/',
        context: ['source' => 'frontend_404'],
    ));

    $opportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/gone',
        context: ['source' => 'frontend_404'],
    ));

    expect(NotFoundOpportunity::query()->count())->toBe(1)
        ->and($opportunity->source_url)->toBe('/gone')
        ->and($opportunity->hit_count)->toBe(2)
        ->and($opportunity->status)->toBe(NotFoundOpportunityStatus::Open);
});

it('suggests redirect targets for matching 404 slugs from existing rules', function (): void {
    UpsertRedirectRuleAction::run(new RedirectRuleData(
        sourceUrl: '/old-product',
        targetUrl: '/products/blue-widget',
    ));

    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/shop/blue-widget',
    ));

    $updated = BuildNotFoundRedirectSuggestionsAction::run();

    expect($updated)->toBe(1)
        ->and(NotFoundOpportunity::query()->first()?->suggested_target_url)->toBe('/products/blue-widget');
});

it('imports seo suite broken link rows as 404 opportunities when seo suite is available', function (): void {
    config(['app.url' => 'https://example.test']);
    Schema::dropIfExists('broken_links');
    Schema::create('broken_links', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('page_id');
        $table->string('target_url');
        $table->integer('http_status')->nullable();
        $table->timestamp('last_checked_at')->nullable();
        $table->timestamps();
    });
    DB::table('broken_links')->insert([
        [
            'page_id' => 10,
            'target_url' => 'https://example.test/missing-page?from=seo',
            'http_status' => 404,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'page_id' => 10,
            'target_url' => '/healthy-page',
            'http_status' => 200,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    // The linking page carries the site the opportunity is recorded against.
    Schema::withoutForeignKeyConstraints(static function (): void {
        DB::table('pages')->insert([
            'id' => 10,
            'name' => 'Linking page',
            'blueprint_id' => 1,
            'layout_id' => 1,
            'site_id' => 1,
            '_lft' => 1,
            '_rgt' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $imported = ImportSeoSuiteBrokenLinksAction::run(SiteAccess::forActor(urlManagerActor()), siteId: 1, languageId: 1);
    $opportunity = NotFoundOpportunity::query()->first();

    expect($imported->created)->toBe(1)
        ->and($opportunity?->source_url)->toBe('/missing-page')
        ->and($opportunity?->site_id)->toBe(1)
        ->and($opportunity?->language_id)->toBe(1)
        ->and($opportunity?->context['source'] ?? null)->toBe('seo_suite_broken_link')
        ->and($opportunity?->context['page_id'] ?? null)->toBe(10);
});

it('converts a 404 opportunity into a managed redirect rule', function (): void {
    $opportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/missing-resource',
        siteId: 1,
        languageId: 1,
        suggestedTargetUrl: '/current-resource',
    ));

    $redirectRule = ConvertNotFoundOpportunityToRedirectAction::run(new ConvertNotFoundOpportunityData(
        opportunityId: urlManagerModelId($opportunity),
        statusCode: 302,
        notes: 'Reviewed by editor.',
    ));

    $opportunity->refresh();

    expect($redirectRule)->toBeInstanceOf(RedirectRule::class)
        ->and($redirectRule->source_url)->toBe('/missing-resource')
        ->and($redirectRule->target_url)->toBe('/current-resource')
        ->and($redirectRule->status_code)->toBe(302)
        ->and($redirectRule->notes)->toBe('Reviewed by editor.')
        ->and($opportunity->status)->toBe(NotFoundOpportunityStatus::Converted)
        ->and($opportunity->redirect_rule_id)->toBe(urlManagerModelId($redirectRule));
});

it('requires a target before converting a 404 opportunity', function (): void {
    $opportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/missing-target',
    ));

    ConvertNotFoundOpportunityToRedirectAction::run(new ConvertNotFoundOpportunityData(
        opportunityId: urlManagerModelId($opportunity),
    ));
})->throws(InvalidArgumentException::class, 'A target URL is required to convert a 404 opportunity.');

it('ignores and reopens 404 opportunities without changing converted rows', function (): void {
    $openOpportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/open-missing',
    ));
    $convertedOpportunity = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/converted-missing',
        suggestedTargetUrl: '/target',
    ));

    ConvertNotFoundOpportunityToRedirectAction::run(new ConvertNotFoundOpportunityData(
        opportunityId: urlManagerModelId($convertedOpportunity),
    ));

    $ignored = SetNotFoundOpportunityStatusAction::run(
        collect([$openOpportunity, $convertedOpportunity->refresh()]),
        NotFoundOpportunityStatus::Ignored,
    );

    expect($ignored)->toBe(1)
        ->and($openOpportunity->refresh()->status)->toBe(NotFoundOpportunityStatus::Ignored)
        ->and($convertedOpportunity->refresh()->status)->toBe(NotFoundOpportunityStatus::Converted);

    $reopened = SetNotFoundOpportunityStatusAction::run($openOpportunity, NotFoundOpportunityStatus::Open);

    expect($reopened)->toBe(1)
        ->and($openOpportunity->refresh()->status)->toBe(NotFoundOpportunityStatus::Open);
});

function urlManagerModelId(Model $model): int
{
    $id = $model->getKey();
    throw_unless(is_int($id), RuntimeException::class, 'Expected an integer URL Manager model ID.');

    return $id;
}

it('reduces a referrer to its page and drops everything that can carry private data', function (?string $header, ?string $expected): void {
    expect(NormalizeReferrerUrlAction::run($header))->toBe($expected);
})->with([
    'query and fragment removed' => ['https://Example.test/blog/post?token=secret&utm_source=x#comments', 'https://example.test/blog/post'],
    'credentials removed' => ['https://user:pass@example.test/page', 'https://example.test/page'],
    'port kept' => ['http://example.test:8080/a', 'http://example.test:8080/a'],
    'bare host gets a root path' => ['https://example.test', 'https://example.test/'],
    'surrounding whitespace' => ['  https://example.test/a  ', 'https://example.test/a'],
    'not http' => ['android-app://com.example/path', null],
    'relative' => ['/just/a/path', null],
    'garbage' => ['http:///', null],
    'empty' => ['', null],
    'missing' => [null, null],
    'matrix parameter with a token' => ['https://x.test/reset/TOKEN123;jsessionid=ABC?x=1', 'https://x.test/reset/TOKEN123'],
    'matrix parameter on every segment' => ['https://x.test/a;k=v/b;k2=v2/c', 'https://x.test/a/b/c'],
    'invalid utf-8' => ["https://x.test/caf\xE9", null],
    'markup in the host' => ['https://<script>.test/a', null],
    'space in the host' => ['https://exa mple.test/a', null],
    'control character' => ["https://x.test/a\x00b", null],
    'underscore host label' => ['https://my_app.example.test/a', 'https://my_app.example.test/a'],
    'bracketed ipv6 host' => ['http://[2001:db8::1]:8080/a', 'http://[2001:db8::1]:8080/a'],
    'invalid ipv6 host' => ['http://[zz]/a', null],
    'leading dash host' => ['https://-bad.test/a', null],
    'backslash' => ['https://x.test/a\\b', null],
    'longer than the column' => ['https://example.test/' . str_repeat('a', 2100), null],
]);

it('keeps the most recent known referrer when a later visit arrives without one', function (): void {
    RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/gone',
        referrerUrl: 'https://search.example/results?q=private',
    ));
    $afterDirectVisit = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(sourceUrl: '/gone'));
    $afterNewReferrer = RecordNotFoundOpportunityAction::run(new NotFoundOpportunityData(
        sourceUrl: '/gone',
        referrerUrl: 'https://blog.example/post#links',
    ));

    expect($afterDirectVisit->last_referrer_url)->toBe('https://search.example/results')
        ->and($afterNewReferrer->last_referrer_url)->toBe('https://blog.example/post')
        ->and(NotFoundOpportunity::query()->count())->toBe(1)
        ->and($afterNewReferrer->hit_count)->toBe(3);
});
