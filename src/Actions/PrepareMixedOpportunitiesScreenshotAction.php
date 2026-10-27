<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\ConvertNotFoundOpportunityData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Fixtures\AssertUrlManagerScreenshotEnvironmentAction;
use Capell\UrlManager\Http\Middleware\RecordNotFoundOpportunityMiddleware;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prepares the three 404 opportunity states the queue documents together: Open,
 * Ignored and Converted. Hits are recorded by the real frontend 404 middleware,
 * including the Referer header, and the status changes use the same actions as
 * the table. An existing record is accepted only when it is already exactly what
 * this fixture produces, or a partial run of it (right referrer, no more hits than it
 * records), which it completes; anything else is a conflict and is left untouched.
 * To reset a workbench that answers 409, prepare it again without --reuse.
 */
final class PrepareMixedOpportunitiesScreenshotAction
{
    /**
     * @return list<array{source: string, hits: int, referer: string|null, referrer: string|null, status: NotFoundOpportunityStatus, target: string|null}>
     */
    public static function definitions(): array
    {
        return [
            [
                'source' => '/screenshot-moved-faq',
                'hits' => 4,
                'referer' => 'https://acme.example/help?utm_source=newsletter',
                'referrer' => 'https://acme.example/help',
                'status' => NotFoundOpportunityStatus::Open,
                'target' => null,
            ],
            [
                'source' => '/screenshot-pricing',
                'hits' => 3,
                'referer' => null,
                'referrer' => null,
                'status' => NotFoundOpportunityStatus::Converted,
                'target' => '/pricing',
            ],
            [
                'source' => '/screenshot-press-kit',
                'hits' => 2,
                'referer' => 'https://news.example/launch#comments',
                'referrer' => 'https://news.example/launch',
                'status' => NotFoundOpportunityStatus::Ignored,
                'target' => null,
            ],
        ];
    }

    public function handle(): void
    {
        AssertUrlManagerScreenshotEnvironmentAction::run();

        // Redirect conversion cannot run inside a database transaction, so every
        // conflict is ruled out before the first record is written. A run stopped
        // part way resumes: it records only the hits still missing, then applies
        // the status. Sources are reserved to this fixture by their screenshot- prefix.
        $plan = [];

        foreach (self::definitions() as $definition) {
            $plan[] = [$definition, ...$this->classify($definition)];
        }

        foreach ($plan as [$definition, $state, $missingHits]) {
            if ($state === 'complete') {
                continue;
            }

            for ($hit = 0; $hit < $missingHits; $hit++) {
                $this->recordHit($definition['source'], $definition['referer']);
            }

            $this->applyStatus($definition);
        }
    }

    /**
     * @param  array{source: string, hits: int, referer: string|null, referrer: string|null, status: NotFoundOpportunityStatus, target: string|null}  $definition
     * @return array{0: 'absent'|'pending'|'complete', 1: int} the state and the number of hits still to record
     */
    private function classify(array $definition): array
    {
        $hash = hash('sha256', $definition['source']);
        $existing = NotFoundOpportunity::query()->whereNull('site_id')->whereNull('language_id')
            ->where('source_hash', $hash)->get();
        abort_if($existing->count() > 1, 409);
        $opportunity = $existing->first();

        if (! $opportunity instanceof NotFoundOpportunity) {
            $this->assertRedirectState($definition, $hash, fixtureRuleAllowed: false);

            return ['absent', $definition['hits']];
        }

        if ($this->matches($opportunity, $definition, $definition['status'], $definition['hits'])) {
            return ['complete', 0];
        }

        // Anything short of complete must be an Open record this fixture started: the
        // right source, referrer and context, and no more hits than it records.
        $recorded = $opportunity->hit_count;
        abort_unless($recorded >= 1 && $recorded <= $definition['hits']
            && $this->matches($opportunity, $definition, NotFoundOpportunityStatus::Open, $recorded), 409);

        $this->assertRedirectState($definition, $hash, fixtureRuleAllowed: $definition['status'] === NotFoundOpportunityStatus::Converted);

        return ['pending', $definition['hits'] - $recorded];
    }

    /**
     * Conversion upserts a redirect rule, which would overwrite a foreign one at the
     * same source, so any redirect rule at the source in any scope is a conflict. The
     * one exception is a record this fixture already converted or part-converted: the
     * exact rule it creates, with every field it sets, may exist.
     *
     * @param  array{source: string, hits: int, referer: string|null, referrer: string|null, status: NotFoundOpportunityStatus, target: string|null}  $definition
     */
    private function assertRedirectState(array $definition, string $hash, bool $fixtureRuleAllowed): void
    {
        foreach (RedirectRule::query()->where('source_hash', $hash)->get() as $rule) {
            abort_unless($fixtureRuleAllowed
                && $rule->site_id === null
                && $rule->language_id === null
                && $rule->target_url === $definition['target']
                && $rule->status_code === 301
                && $rule->match_type === RedirectMatchType::Exact
                && $rule->status === RedirectRuleStatus::Active
                && $rule->priority === 0
                && $rule->preserve_query === true
                && $rule->notes === null, 409);
        }
    }

    /**
     * @param  array{source: string, hits: int, referer: string|null, referrer: string|null, status: NotFoundOpportunityStatus, target: string|null}  $definition
     */
    private function applyStatus(array $definition): void
    {
        $opportunity = NotFoundOpportunity::query()->whereNull('site_id')->whereNull('language_id')
            ->where('source_hash', hash('sha256', $definition['source']))->first();
        abort_unless($opportunity instanceof NotFoundOpportunity, 409);
        $opportunityId = $opportunity->getKey();
        abort_unless(is_int($opportunityId), 409);

        match ($definition['status']) {
            NotFoundOpportunityStatus::Ignored => SetNotFoundOpportunityStatusAction::run($opportunity, NotFoundOpportunityStatus::Ignored),
            NotFoundOpportunityStatus::Converted => ConvertNotFoundOpportunityToRedirectAction::run(
                new ConvertNotFoundOpportunityData($opportunityId, $definition['target']),
            ),
            NotFoundOpportunityStatus::Open => null,
        };
    }

    private function recordHit(string $source, ?string $referer): void
    {
        $request = Request::create($source, server: $referer === null ? [] : ['HTTP_REFERER' => $referer]);

        resolve(RecordNotFoundOpportunityMiddleware::class)->handle(
            $request,
            static fn (): Response => new Response('', Response::HTTP_NOT_FOUND),
        );
    }

    /**
     * @param  array{source: string, hits: int, referer: string|null, referrer: string|null, status: NotFoundOpportunityStatus, target: string|null}  $definition
     */
    private function matches(NotFoundOpportunity $opportunity, array $definition, NotFoundOpportunityStatus $status, int $hits): bool
    {
        if ($opportunity->source_url !== $definition['source']
            || $opportunity->hit_count !== $hits
            || $opportunity->last_referrer_url !== $definition['referrer']
            || $opportunity->status !== $status
            || $opportunity->context !== ['source' => 'frontend_404_middleware']) {
            return false;
        }

        if ($status !== NotFoundOpportunityStatus::Converted) {
            return $opportunity->redirect_rule_id === null && $opportunity->suggested_target_url === null;
        }

        $rule = $opportunity->redirectRule;

        return $rule instanceof RedirectRule && $rule->target_url === $definition['target']
            && $opportunity->suggested_target_url === $definition['target'];
    }
}
