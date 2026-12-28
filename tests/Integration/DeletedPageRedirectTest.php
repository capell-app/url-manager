<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Integration;

use Capell\Core\Events\PageDeleted;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\UrlManager\Actions\ResolveNearestPublishedAncestorUrlAction;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Actions\UpsertRedirectRuleAction;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Listeners\RecordRedirectForDeletedPage;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\DeletedPageRedirectChoice;
use Capell\UrlManager\Tests\UrlManagerTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Override;
use Spatie\Activitylog\ActivitylogServiceProvider;

final class DeletedPageRedirectTest extends UrlManagerTestCase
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
        Event::listen(PageDeleted::class, [RecordRedirectForDeletedPage::class, 'handle']);
        app()->singleton(DeletedPageRedirectChoice::class);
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

    public function test_a_deleted_page_with_no_chosen_target_answers_410_gone(): void
    {
        [, $child] = $this->parentAndChild();
        $url = $this->urlOf($child);

        $child->delete();

        $rule = RedirectRule::query()->where('source_url', $url)->sole();
        $this->assertSame(410, $rule->status_code);
        $resolution = ResolveRedirectRuleAction::run($url, 1, 1, recordHit: false, statusCode: 410);
        $this->assertNotNull($resolution);
        $this->assertSame(410, $resolution->statusCode);
    }

    public function test_a_page_deleted_in_code_leaves_the_redirects_that_are_there(): void
    {
        [$parent, $child] = $this->parentAndChild();
        [, $other] = $this->parentAndChild('other', 'page');
        $rules = [$this->urlOf($child) => '/chosen', $this->urlOf($parent) => '/for-every-site', $this->urlOf($other) => '/disabled'];
        UpsertRedirectRuleAction::run(new RedirectRuleData($this->urlOf($child), '/chosen', siteId: 1, languageId: 1));
        UpsertRedirectRuleAction::run(new RedirectRuleData($this->urlOf($parent), '/for-every-site'));
        UpsertRedirectRuleAction::run(new RedirectRuleData($this->urlOf($other), '/disabled', siteId: 1, languageId: 1, status: RedirectRuleStatus::Inactive));

        $child->delete();
        $parent->delete();
        $other->delete();

        $this->assertSame($rules, RedirectRule::query()->orderBy('id')->pluck('target_url', 'source_url')->all());
        $this->assertSame(3, RedirectRule::query()->where('status_code', 301)->count());
    }

    public function test_an_editor_who_chooses_no_target_replaces_the_redirect(): void
    {
        [, $child] = $this->parentAndChild();
        $url = $this->urlOf($child);
        UpsertRedirectRuleAction::run(new RedirectRuleData($url, '/chosen', siteId: 1, languageId: 1));

        resolve(DeletedPageRedirectChoice::class)->remember(DeletedPageRedirectChoice::keyFor($child), null, null);
        $child->delete();

        $this->assertSame(410, RedirectRule::query()->where('source_url', $url)->sole()->status_code);
    }

    public function test_a_chosen_target_records_a_permanent_redirect(): void
    {
        [$parent, $child] = $this->parentAndChild();
        $url = $this->urlOf($child);
        $target = $this->urlOf($parent);

        resolve(DeletedPageRedirectChoice::class)->remember(DeletedPageRedirectChoice::keyFor($child), $target, $target);
        $child->delete();

        $rule = RedirectRule::query()->where('source_url', $url)->sole();
        $this->assertSame(301, $rule->status_code);
        $this->assertSame($target, $rule->target_url);
    }

    public function test_the_nearest_published_ancestor_is_offered_and_unpublished_ones_are_skipped(): void
    {
        [$parent, $child] = $this->parentAndChild();

        $this->assertSame($this->urlOf($parent), ResolveNearestPublishedAncestorUrlAction::run($child, 1));

        $parent->forceFill(['visible_until' => now()->subDay()])->saveQuietly();

        $this->assertNotSame($this->urlOf($parent), ResolveNearestPublishedAncestorUrlAction::run($child->refresh(), 1));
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

    /** @return array{Page, Page} */
    private function parentAndChild(string $parentSlug = 'docs', string $childSlug = 'guide'): array
    {
        $parent = Model::withoutEvents(fn (): Page => Page::factory()->published()->createOne([
            'site_id' => 1, 'blueprint_id' => 1, 'layout_id' => 1,
        ]));
        Translation::factory()->translatable($parent)->slug($parentSlug)->createOne(['language_id' => 1]);
        $child = Model::withoutEvents(fn (): Page => Page::factory()->published()->createOne([
            'site_id' => 1, 'blueprint_id' => 1, 'layout_id' => 1, 'parent_id' => $parent->getKey(),
        ]));
        Translation::factory()->translatable($child)->slug($childSlug)->createOne(['language_id' => 1]);

        return [$parent->refresh(), $child->refresh()];
    }

    private function urlOf(Page $page): string
    {
        return PageUrl::query()->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())->whereNull('type')->sole()->url;
    }
}
