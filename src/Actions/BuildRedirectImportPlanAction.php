<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\UrlManager\Data\PlannedRedirectImportRowData;
use Capell\UrlManager\Data\RedirectImportPlanData;
use Capell\UrlManager\Data\RedirectImportSourceData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use ValueError;

/** @method static RedirectImportPlanData run(RedirectImportSourceData $source) */
final class BuildRedirectImportPlanAction
{
    use AsFake;
    use AsObject;

    public function handle(RedirectImportSourceData $source): RedirectImportPlanData
    {
        $sourceDigest = BuildRedirectImportPayloadDigestAction::run($source->rows);
        $rows = [];
        $errors = [];
        $siteIds = [];
        $languageIds = [];
        $createRowNumbers = [];
        $updateRowNumbers = [];
        $conflictRowNumbers = [];
        $invalidRowNumbers = [];
        $seenRuleKeys = [];

        foreach ($source->rows as $index => $sourceRow) {
            $rowNumber = $index + 1;

            try {
                $row = $this->normalizeRow($sourceRow, $rowNumber);
                $rows[] = $row;

                if ($row->siteId !== null) {
                    $siteIds[] = $row->siteId;
                }

                if ($row->languageId !== null) {
                    $languageIds[] = $row->languageId;
                }

                $ruleKey = $this->ruleKey($row);
                $ruleDigest = BuildRedirectImportPayloadDigestAction::run($row->rulePayload());

                if (isset($seenRuleKeys[$ruleKey])) {
                    /** @var array{row_number: int, digest: string} $firstRule */
                    $firstRule = $seenRuleKeys[$ruleKey];
                    $message = hash_equals($firstRule['digest'], $ruleDigest)
                        ? __('capell-url-manager::validation.import_duplicate_rule', [
                            'row' => $firstRule['row_number'],
                        ])
                        : __('capell-url-manager::validation.import_competing_rule', [
                            'row' => $firstRule['row_number'],
                        ]);
                    $conflictRowNumbers[] = $rowNumber;
                    $invalidRowNumbers[] = $rowNumber;
                    $errors[] = $this->rowError($rowNumber, (string) $message);

                    continue;
                }

                $seenRuleKeys[$ruleKey] = [
                    'row_number' => $rowNumber,
                    'digest' => $ruleDigest,
                ];

                if ($row->existingRuleId === null) {
                    $createRowNumbers[] = $rowNumber;
                } else {
                    $updateRowNumbers[] = $rowNumber;
                }
            } catch (InvalidArgumentException|ValidationException|ValueError $throwable) {
                $invalidRowNumbers[] = $rowNumber;
                $errors[] = $this->rowError($rowNumber, $throwable->getMessage());
            }
        }

        $loopRowNumbers = $this->loopRowNumbers($rows);

        foreach ($loopRowNumbers as $rowNumber) {
            if (! in_array($rowNumber, $invalidRowNumbers, true)) {
                $invalidRowNumbers[] = $rowNumber;
                $errors[] = $this->rowError(
                    $rowNumber,
                    (string) __('capell-url-manager::validation.redirect_loop'),
                );
            }
        }

        $createRowNumbers = array_values(array_diff($createRowNumbers, $loopRowNumbers));
        $updateRowNumbers = array_values(array_diff($updateRowNumbers, $loopRowNumbers));
        $siteIds = $this->sortedUniqueIntegers($siteIds);
        $languageIds = $this->sortedUniqueIntegers($languageIds);
        $invalidRowNumbers = $this->sortedUniqueIntegers($invalidRowNumbers);

        $plan = new RedirectImportPlanData(
            source: $source,
            rows: $rows,
            errors: $errors,
            sourceDigest: $sourceDigest,
            planDigest: '',
            siteIds: $siteIds,
            languageIds: $languageIds,
            createRowNumbers: $createRowNumbers,
            updateRowNumbers: $updateRowNumbers,
            conflictRowNumbers: $conflictRowNumbers,
            invalidRowNumbers: $invalidRowNumbers,
            totalRows: count($source->rows),
        );

        return new RedirectImportPlanData(
            source: $plan->source,
            rows: $plan->rows,
            errors: $plan->errors,
            sourceDigest: $plan->sourceDigest,
            planDigest: BuildRedirectImportPayloadDigestAction::run($plan->digestPayload()),
            siteIds: $plan->siteIds,
            languageIds: $plan->languageIds,
            createRowNumbers: $plan->createRowNumbers,
            updateRowNumbers: $plan->updateRowNumbers,
            conflictRowNumbers: $plan->conflictRowNumbers,
            invalidRowNumbers: $plan->invalidRowNumbers,
            totalRows: $plan->totalRows,
        );
    }

    /**
     * @param  array<string, mixed>  $sourceRow
     */
    private function normalizeRow(array $sourceRow, int $rowNumber): PlannedRedirectImportRowData
    {
        $sourceUrl = $this->requiredString($sourceRow, 'source_url');
        $statusCode = $this->integer($sourceRow, 'status_code', 301);
        $matchType = RedirectMatchType::from($this->string($sourceRow, 'match_type', RedirectMatchType::Exact->value));
        $status = RedirectRuleStatus::from($this->string($sourceRow, 'status', RedirectRuleStatus::Active->value));
        $targetUrl = $statusCode === 410
            ? $this->optionalString($sourceRow, 'target_url')
            : $this->requiredString($sourceRow, 'target_url');
        $siteId = $this->nullableInteger($sourceRow, 'site_id');
        $languageId = $this->nullableInteger($sourceRow, 'language_id');
        $this->assertScopeExists($siteId, Site::class, 'site_id');
        $this->assertScopeExists($languageId, Language::class, 'language_id');
        $priority = $this->integer($sourceRow, 'priority', 0);
        $preserveQuery = $this->boolean($sourceRow, 'preserve_query', true);
        $notes = $this->nullableString($sourceRow, 'notes');

        $ruleData = new RedirectRuleData(
            sourceUrl: $sourceUrl,
            targetUrl: $targetUrl,
            siteId: $siteId,
            languageId: $languageId,
            statusCode: $statusCode,
            matchType: $matchType,
            status: $status,
            priority: $priority,
            preserveQuery: $preserveQuery,
            notes: $notes,
        );
        $prepared = PrepareRedirectRuleDataAction::run($ruleData);
        $existingRule = $this->existingRule($prepared->sourceUrl, $matchType, $siteId, $languageId);

        if ($existingRule instanceof RedirectRule) {
            $prepared = PrepareRedirectRuleDataAction::run($ruleData, $this->redirectRuleId($existingRule));
        }

        return new PlannedRedirectImportRowData(
            rowNumber: $rowNumber,
            sourceUrl: $prepared->sourceUrl,
            targetUrl: $prepared->targetUrl,
            siteId: $siteId,
            languageId: $languageId,
            statusCode: $statusCode,
            matchType: $matchType,
            status: $status,
            priority: $prepared->priority,
            preserveQuery: $preserveQuery,
            notes: $notes,
            existingRuleId: $existingRule instanceof RedirectRule
                ? $this->redirectRuleId($existingRule)
                : null,
            existingRuleDigest: $existingRule instanceof RedirectRule
                ? BuildRedirectImportRuleFingerprintAction::run($existingRule)
                : null,
        );
    }

    private function existingRule(
        string $sourceUrl,
        RedirectMatchType $matchType,
        ?int $siteId,
        ?int $languageId,
    ): ?RedirectRule {
        /** @var RedirectRule|null $redirectRule */
        $redirectRule = RedirectRule::query()
            ->where('site_scope_key', $siteId ?? 0)
            ->where('language_scope_key', $languageId ?? 0)
            ->where('source_hash', hash('sha256', $sourceUrl))
            ->where('match_type', $matchType->value)
            ->first();

        return $redirectRule;
    }

    private function redirectRuleId(RedirectRule $redirectRule): int
    {
        $redirectRuleId = $redirectRule->getKey();

        throw_unless(is_int($redirectRuleId), LogicException::class);

        return $redirectRuleId;
    }

    /**
     * @param  class-string<Site|Language>  $modelClass
     */
    private function assertScopeExists(?int $scopeId, string $modelClass, string $field): void
    {
        if ($scopeId === null) {
            return;
        }

        throw_unless(
            $scopeId > 0 && $modelClass::query()->whereKey($scopeId)->exists(),
            InvalidArgumentException::class,
            __('capell-url-manager::validation.import_scope_not_found', [
                'field' => $field,
                'id' => $scopeId,
            ]),
        );
    }

    /**
     * @param  list<PlannedRedirectImportRowData>  $rows
     * @return list<int>
     */
    private function loopRowNumbers(array $rows): array
    {
        $plannedRuleKeys = [];

        foreach ($rows as $row) {
            $plannedRuleKeys[$this->ruleKey($row)] = true;
        }

        $candidates = [];
        $siteIds = [];
        $languageIds = [];

        foreach (
            RedirectRule::query()
                ->where('status', RedirectRuleStatus::Active->value)
                ->where('match_type', RedirectMatchType::Exact->value)
                ->where('status_code', '!=', 410)
                ->get() as $existingRule
        ) {
            $existingRow = new PlannedRedirectImportRowData(
                rowNumber: 0,
                sourceUrl: $existingRule->source_url,
                targetUrl: $existingRule->target_url,
                siteId: $existingRule->site_id,
                languageId: $existingRule->language_id,
                statusCode: $existingRule->status_code,
                matchType: $existingRule->match_type,
                status: $existingRule->status,
                priority: $existingRule->priority,
            );

            if (isset($plannedRuleKeys[$this->ruleKey($existingRow)])) {
                continue;
            }

            $candidates[] = $existingRow;
            $siteIds[] = $existingRow->siteId;
            $languageIds[] = $existingRow->languageId;
        }

        foreach ($rows as $row) {
            $siteIds[] = $row->siteId;
            $languageIds[] = $row->languageId;

            if (
                $row->matchType === RedirectMatchType::Exact
                && $row->status === RedirectRuleStatus::Active
                && $row->statusCode !== 410
                && parse_url($row->targetUrl, PHP_URL_HOST) === null
            ) {
                $candidates[] = $row;
            }
        }

        $siteIds = array_values(array_unique($siteIds, SORT_REGULAR));
        $languageIds = array_values(array_unique($languageIds, SORT_REGULAR));
        $loopRows = [];

        foreach ($siteIds as $siteId) {
            foreach ($languageIds as $languageId) {
                $loopRows = [
                    ...$loopRows,
                    ...$this->loopRowsForRuntimeScope($candidates, $siteId, $languageId),
                ];
            }
        }

        return $this->sortedUniqueIntegers($loopRows);
    }

    /**
     * @param  list<PlannedRedirectImportRowData>  $candidates
     * @return list<int>
     */
    private function loopRowsForRuntimeScope(array $candidates, ?int $siteId, ?int $languageId): array
    {
        $effectiveRules = [];

        foreach ($candidates as $candidate) {
            if (
                ($candidate->siteId !== null && $candidate->siteId !== $siteId)
                || ($candidate->languageId !== null && $candidate->languageId !== $languageId)
            ) {
                continue;
            }

            $current = $effectiveRules[$candidate->sourceUrl] ?? null;

            if (
                ! $current instanceof PlannedRedirectImportRowData
                || $this->runtimePrecedence($candidate) > $this->runtimePrecedence($current)
            ) {
                $effectiveRules[$candidate->sourceUrl] = $candidate;
            }
        }

        $loopRows = [];

        foreach (array_keys($effectiveRules) as $startUrl) {
            $positions = [];
            $path = [];
            $sourceUrl = $startUrl;

            while (isset($effectiveRules[$sourceUrl])) {
                if (isset($positions[$sourceUrl])) {
                    foreach (array_slice($path, $positions[$sourceUrl]) as $loopUrl) {
                        $rowNumber = $effectiveRules[$loopUrl]->rowNumber;

                        if ($rowNumber > 0) {
                            $loopRows[] = $rowNumber;
                        }
                    }

                    break;
                }

                $positions[$sourceUrl] = count($path);
                $path[] = $sourceUrl;
                $targetUrl = $effectiveRules[$sourceUrl]->targetUrl;
                // Sources are compared without capitals, query and anchor, which a target keeps.
                $sourceUrl = $targetUrl === '' ? '' : NormalizeManagedUrlAction::run($targetUrl, allowAbsolute: true);
            }
        }

        return $loopRows;
    }

    private function runtimePrecedence(PlannedRedirectImportRowData $row): int
    {
        return ($row->siteId !== null ? 1_000_000 : 0)
            + ($row->languageId !== null ? 100_000 : 0)
            + $row->priority;
    }

    private function ruleKey(PlannedRedirectImportRowData $row): string
    {
        return BuildRedirectImportPayloadDigestAction::run([
            $row->siteId,
            $row->languageId,
            hash('sha256', $row->sourceUrl),
            $row->matchType->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function requiredString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        throw_unless(
            is_string($value) && trim($value) !== '',
            InvalidArgumentException::class,
            __('capell-url-manager::validation.csv_required_field', ['field' => $key]),
        );

        return trim($value);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function optionalString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        throw_unless(
            $value === null || is_string($value),
            InvalidArgumentException::class,
            __('capell-url-manager::validation.csv_field_invalid', ['field' => $key]),
        );

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function nullableString(array $row, string $key): ?string
    {
        $value = $this->optionalString($row, $key);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function string(array $row, string $key, string $default): string
    {
        if (! array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
            return $default;
        }

        return strtolower($this->requiredString($row, $key));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function integer(array $row, string $key, int $default): int
    {
        return $this->nullableInteger($row, $key) ?? $default;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function nullableInteger(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        throw_unless(
            is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1,
            InvalidArgumentException::class,
            __('capell-url-manager::validation.csv_field_invalid', ['field' => $key]),
        );

        return (int) trim($value);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function boolean(array $row, string $key, bool $default): bool
    {
        $value = $row[$key] ?? null;

        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1' || (is_string($value) && strtolower(trim($value)) === 'true')) {
            return true;
        }

        if ($value === 0 || $value === '0' || (is_string($value) && strtolower(trim($value)) === 'false')) {
            return false;
        }

        throw new InvalidArgumentException((string) __('capell-url-manager::validation.csv_field_invalid', [
            'field' => $key,
        ]));
    }

    private function rowError(int $rowNumber, string $message): string
    {
        return (string) __('capell-url-manager::validation.csv_row_error', [
            'row' => $rowNumber,
            'message' => $message,
        ]);
    }

    /**
     * @param  list<int>  $values
     * @return list<int>
     */
    private function sortedUniqueIntegers(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
