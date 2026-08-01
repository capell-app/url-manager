<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\PlannedRedirectImportRowData;
use Capell\UrlManager\Data\RedirectImportPlanData;
use Capell\UrlManager\Data\RedirectImportReceiptData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static RedirectImportReceiptData run(RedirectImportPlanData $plan) */
final class ApplyRedirectImportPlanAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly RedirectGraphMutationMutex $graphMutex,
    ) {}

    public function handle(RedirectImportPlanData $plan): RedirectImportReceiptData
    {
        $this->assertIntegrity($plan);

        throw_if(
            $plan->invalidRowNumbers !== [] || $plan->errors !== [],
            InvalidArgumentException::class,
            __('capell-url-manager::validation.import_plan_invalid'),
        );
        if ($plan->rows === []) {
            return new RedirectImportReceiptData(0, 0, 0, $plan->sourceDigest, $plan->planDigest);
        }

        return $this->graphMutex->run(
            fn (): RedirectImportReceiptData => $this->applyUnderLock($plan),
        );
    }

    private function applyUnderLock(RedirectImportPlanData $plan): RedirectImportReceiptData
    {
        /** @var array{created: int, updated: int} $counts */
        $counts = DB::transaction(function () use ($plan): array {
            $revalidatedPlan = BuildRedirectImportPlanAction::run($plan->source);

            throw_if(
                $revalidatedPlan->invalidRowNumbers !== [] || $revalidatedPlan->errors !== [],
                InvalidArgumentException::class,
                __('capell-url-manager::validation.import_plan_invalid'),
            );
            throw_unless(
                hash_equals($plan->planDigest, $revalidatedPlan->planDigest),
                InvalidArgumentException::class,
                __('capell-url-manager::validation.import_plan_stale'),
            );

            $validatedRows = [];

            foreach ($revalidatedPlan->rows as $row) {
                $existingRule = $this->assertDatabaseState($row);
                $prepared = PrepareRedirectRuleDataAction::run(
                    $this->ruleData($row),
                    $existingRule instanceof RedirectRule ? $this->redirectRuleId($existingRule) : null,
                );

                throw_unless(
                    $prepared->sourceUrl === $row->sourceUrl
                    && $prepared->targetUrl === $row->targetUrl
                    && $prepared->priority === $row->priority,
                    InvalidArgumentException::class,
                    __('capell-url-manager::validation.import_plan_stale'),
                );

                $validatedRows[] = [$row, $existingRule];
            }

            $created = 0;
            $updated = 0;

            foreach ($validatedRows as [$row, $existingRule]) {
                /** @var PlannedRedirectImportRowData $row */
                if ($existingRule instanceof RedirectRule) {
                    $this->compareAndSwapUpdate($existingRule, $row);
                    $updated++;
                } else {
                    $redirectRule = new RedirectRule;
                    $redirectRule->fill($this->attributes($row));
                    $redirectRule->save();
                    $created++;
                }
            }

            return ['created' => $created, 'updated' => $updated];
        });

        try {
            InvalidateRedirectRuleRuntimeCacheAction::run();
            $cacheInvalidated = true;
        } catch (Throwable) {
            $cacheInvalidated = false;
        }

        return new RedirectImportReceiptData(
            created: $counts['created'],
            updated: $counts['updated'],
            conflicts: count($plan->conflictRowNumbers),
            sourceDigest: $plan->sourceDigest,
            planDigest: $plan->planDigest,
            runtimeCacheInvalidated: $cacheInvalidated,
            runtimeCacheInvalidationPending: ! $cacheInvalidated,
        );
    }

    private function assertIntegrity(RedirectImportPlanData $plan): void
    {
        throw_unless(
            hash_equals(
                $plan->sourceDigest,
                BuildRedirectImportPayloadDigestAction::run($plan->source->rows),
            ),
            InvalidArgumentException::class,
            __('capell-url-manager::validation.import_source_digest_mismatch'),
        );

        throw_unless(
            hash_equals(
                $plan->planDigest,
                BuildRedirectImportPayloadDigestAction::run($plan->digestPayload()),
            ),
            InvalidArgumentException::class,
            __('capell-url-manager::validation.import_plan_digest_mismatch'),
        );
    }

    private function assertDatabaseState(PlannedRedirectImportRowData $row): ?RedirectRule
    {
        $ruleByKey = $this->findRuleByKey($row);

        if ($row->existingRuleId === null) {
            throw_if(
                $ruleByKey instanceof RedirectRule,
                InvalidArgumentException::class,
                __('capell-url-manager::validation.import_plan_stale'),
            );

            return null;
        }

        /** @var RedirectRule|null $existingRule */
        $existingRule = RedirectRule::query()->find($row->existingRuleId);

        throw_unless(
            $existingRule instanceof RedirectRule
            && $ruleByKey instanceof RedirectRule
            && $ruleByKey->is($existingRule)
            && $row->existingRuleDigest !== null
            && hash_equals($row->existingRuleDigest, BuildRedirectImportRuleFingerprintAction::run($existingRule)),
            InvalidArgumentException::class,
            __('capell-url-manager::validation.import_plan_stale'),
        );

        return $existingRule;
    }

    private function findRuleByKey(PlannedRedirectImportRowData $row): ?RedirectRule
    {
        /** @var RedirectRule|null $redirectRule */
        $redirectRule = RedirectRule::query()
            ->where('site_scope_key', $row->siteId ?? 0)
            ->where('language_scope_key', $row->languageId ?? 0)
            ->where('source_hash', hash('sha256', $row->sourceUrl))
            ->where('match_type', $row->matchType->value)
            ->first();

        return $redirectRule;
    }

    private function compareAndSwapUpdate(RedirectRule $existingRule, PlannedRedirectImportRowData $row): void
    {
        $updated = RedirectRule::query()
            ->whereKey($existingRule->getKey())
            ->where('site_id', $existingRule->site_id)
            ->where('language_id', $existingRule->language_id)
            ->where('source_url', $existingRule->source_url)
            ->where('target_url', $existingRule->target_url)
            ->where('status_code', $existingRule->status_code)
            ->where('match_type', $existingRule->match_type->value)
            ->where('status', $existingRule->status->value)
            ->where('priority', $existingRule->priority)
            ->where('preserve_query', $existingRule->preserve_query)
            ->where('notes', $existingRule->notes)
            ->update($this->attributes($row));

        throw_unless(
            $updated === 1,
            InvalidArgumentException::class,
            __('capell-url-manager::validation.import_plan_stale'),
        );
    }

    private function redirectRuleId(RedirectRule $redirectRule): int
    {
        $redirectRuleId = $redirectRule->getKey();

        throw_unless(is_int($redirectRuleId), LogicException::class);

        return $redirectRuleId;
    }

    private function ruleData(PlannedRedirectImportRowData $row): RedirectRuleData
    {
        return new RedirectRuleData(
            sourceUrl: $row->sourceUrl,
            targetUrl: $row->targetUrl,
            siteId: $row->siteId,
            languageId: $row->languageId,
            statusCode: $row->statusCode,
            matchType: $row->matchType,
            status: $row->status,
            priority: $row->priority,
            preserveQuery: $row->preserveQuery,
            notes: $row->notes,
        );
    }

    /** @return array<string, bool|int|string|null> */
    private function attributes(PlannedRedirectImportRowData $row): array
    {
        return [
            'site_id' => $row->siteId,
            'site_scope_key' => $row->siteId ?? 0,
            'language_id' => $row->languageId,
            'language_scope_key' => $row->languageId ?? 0,
            'source_url' => $row->sourceUrl,
            'source_hash' => hash('sha256', $row->sourceUrl),
            'target_url' => $row->targetUrl,
            'target_hash' => hash('sha256', $row->targetUrl),
            'status_code' => $row->statusCode,
            'match_type' => $row->matchType->value,
            'status' => $row->status->value,
            'priority' => $row->priority,
            'preserve_query' => $row->preserveQuery,
            'notes' => $row->notes,
        ];
    }
}
