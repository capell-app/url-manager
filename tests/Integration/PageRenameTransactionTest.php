<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Integration;

use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Listeners\RecordRedirectForChangedPageUrl;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Tests\UrlManagerTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\ActivitylogServiceProvider;

final class PageRenameTransactionTest extends UrlManagerTestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['create_activity_log_table', 'add_event_column_to_activity_log_table', 'add_batch_uuid_column_to_activity_log_table'] as $migrationName) {
            require_once dirname(__DIR__, 4) . '/vendor/spatie/laravel-activitylog/database/migrations/' . $migrationName . '.php.stub';
            $migrationClass = Str::studly($migrationName);
            $migration = new $migrationClass;
            $this->assertInstanceOf(Migration::class, $migration);
            $up = [$migration, 'up'];
            $this->assertIsCallable($up);
            $up();
        }
        Event::listen(PageUrlChanged::class, [RecordRedirectForChangedPageUrl::class, 'handle']);
        config(['capell-url-manager.redirects.create_prefix_redirect_on_parent_move' => false]);
    }

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            RefreshDatabaseState::$migrated = false;
        }
    }

    /** @return array<string, array{int}> */
    public static function languages(): array
    {
        return ['English' => [1], 'French' => [2]];
    }

    #[DataProvider('languages')]
    public function test_published_slug_rename_records_one_redirect_only_after_commit(int $languageId): void
    {
        $translation = $this->publishedTranslation($languageId);

        DB::transaction(function () use ($translation): void {
            $this->rename($translation, 'renamed');
            $this->assertSame('/renamed', $this->canonicalUrl($translation));
            $this->assertSame(0, RedirectRule::query()->count());
        });

        $this->assertSame('/renamed', $this->canonicalUrl($translation));
        $this->assertSame(1, RedirectRule::query()->count());
        $rule = RedirectRule::query()->sole();
        $this->assertSame('/original', $rule->source_url);
        $this->assertSame('/renamed', $rule->target_url);
        $this->assertSame(1, $rule->site_id);
        $this->assertSame($languageId, $rule->language_id);

        // Re-saving an unchanged slug must not enqueue or duplicate a redirect.
        DB::transaction(fn () => $this->rename($translation, 'renamed'));
        $this->assertSame(1, RedirectRule::query()->count());
        $this->assertSame($rule->id, RedirectRule::query()->sole()->id);
    }

    public function test_outer_rollback_discards_redirects_from_a_committed_inner_save(): void
    {
        $translation = $this->publishedTranslation();
        $rollback = new RuntimeException('Roll back the page save.');
        $caught = null;

        try {
            DB::transaction(function () use ($translation, $rollback): void {
                DB::transaction(fn () => $this->rename($translation, 'rolled-back'));
                $this->assertSame(0, RedirectRule::query()->count());
                throw $rollback;
            });
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($rollback, $caught);
        $this->assertSame('/original', $this->canonicalUrl($translation));
        $this->assertSame('original', $translation->refresh()->slug);
        $this->assertSame(0, RedirectRule::query()->count());

        // A subsequent commit must not revive a rolled-back callback.
        DB::transaction(fn () => $this->rename($translation, 'committed'));
        $this->assertSame(1, RedirectRule::query()->count());
        $this->assertSame('/committed', RedirectRule::query()->sole()->target_url);
    }

    public function test_a_page_renamed_onto_an_address_with_a_redirect_gets_the_visitors_of_its_old_address(): void
    {
        $translation = $this->publishedTranslation();
        UpsertRedirectRuleAction::run(new RedirectRuleData(
            sourceUrl: '/middle',
            targetUrl: '/final',
            siteId: 1,
            languageId: 1,
        ));

        DB::transaction(function () use ($translation): void {
            $this->rename($translation, 'middle');
            $this->assertSame(1, RedirectRule::query()->count());
        });

        $this->assertSame(2, RedirectRule::query()->count());
        $this->assertSame('/middle', RedirectRule::query()->where('source_url', '/original')->sole()->target_url);
        $resolution = ResolveRedirectRuleAction::run('/original', 1, 1, recordHit: false);
        $this->assertNotNull($resolution);
        $this->assertSame('/middle', $resolution->targetUrl);
    }

    public function test_committed_rename_keeps_default_child_prefix_redirects(): void
    {
        config(['capell-url-manager.redirects.create_prefix_redirect_on_parent_move' => true]);
        $translation = $this->publishedTranslation();

        DB::transaction(function () use ($translation): void {
            $this->rename($translation, 'renamed');
            $this->assertSame(0, RedirectRule::query()->count());
        });

        $this->assertSame(2, RedirectRule::query()->count());
        foreach ([RedirectMatchType::Exact, RedirectMatchType::Prefix] as $matchType) {
            $rule = RedirectRule::query()->where('match_type', $matchType->value)->sole();
            $this->assertSame('/original', $rule->source_url);
            $this->assertSame('/renamed', $rule->target_url);
        }
        $resolution = ResolveRedirectRuleAction::run('/original/child', 1, 1, recordHit: false);
        $this->assertNotNull($resolution);
        $this->assertSame('/renamed/child', $resolution->targetUrl);
    }

    /** @return array<int, class-string> */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...parent::getPackageProviders($app), ActivitylogServiceProvider::class];
    }

    #[Override]
    protected function defineEnvironment(mixed $app): void
    {
        parent::defineEnvironment($app);
        Config::set('database.connections.sqlite.database', ':memory:');
    }

    #[Override]
    protected function beforeTruncatingDatabase(): void
    {
        parent::beforeTruncatingDatabase();
        // Each application boot has a new in-memory database, with no wrapping
        // test transaction that could hide the production commit boundary.
        RefreshDatabaseState::$migrated = false;
    }

    private function publishedTranslation(int $languageId = 1): Translation
    {
        $page = Model::withoutEvents(fn (): Page => Page::factory()->published()->createOne([
            'site_id' => 1, 'blueprint_id' => 1, 'layout_id' => 1,
        ]));

        return Translation::factory()->translatable($page)->slug('original')->createOne(['language_id' => $languageId]);
    }

    private function rename(Translation $translation, string $slug): void
    {
        $translation->forceFill(['title' => ucfirst($slug), 'meta' => ['slug' => $slug]])->save();
    }

    private function canonicalUrl(Translation $translation): string
    {
        return PageUrl::query()->where('pageable_type', $translation->translatable_type)
            ->where('pageable_id', $translation->translatable_id)
            ->where('language_id', $translation->language_id)->whereNull('type')->sole()->url;
    }
}
