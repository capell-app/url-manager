<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\RedirectImportResultData;
use Capell\UrlManager\Data\RedirectImportSourceData;
use Capell\UrlManager\Data\RedirectRuleData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static RedirectImportResultData run(iterable<int, array<string, mixed>> $rows) */
final class ImportRedirectRulesAction
{
    use AsFake;
    use AsObject;

    /** @param iterable<int, array<string, mixed>> $rows */
    public function handle(iterable $rows): RedirectImportResultData
    {
        $sourceRows = $this->sourceRows($rows);
        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($sourceRows as $index => $sourceRow) {
            try {
                $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData([$sourceRow]));

                if ($plan->invalidRowNumbers !== []) {
                    $skipped++;

                    foreach ($plan->errors as $error) {
                        $errors[] = $this->rowError($index + 1, preg_replace('/^Row 1: /', '', $error) ?? $error);
                    }

                    continue;
                }

                $normalizedRow = $plan->rows[0];
                UpsertRedirectRuleAction::run(new RedirectRuleData(
                    sourceUrl: $normalizedRow->sourceUrl,
                    targetUrl: $normalizedRow->targetUrl,
                    siteId: $normalizedRow->siteId,
                    languageId: $normalizedRow->languageId,
                    statusCode: $normalizedRow->statusCode,
                    matchType: $normalizedRow->matchType,
                    status: $normalizedRow->status,
                    priority: $normalizedRow->priority,
                    preserveQuery: $normalizedRow->preserveQuery,
                    notes: $normalizedRow->notes,
                ));
                $imported++;
            } catch (Throwable $throwable) {
                $skipped++;
                $errors[] = $this->rowError($index + 1, $throwable->getMessage());
            }
        }

        return new RedirectImportResultData(
            imported: $imported,
            skipped: $skipped,
            errors: $errors,
        );
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sourceRows(iterable $rows): array
    {
        return is_array($rows)
            ? array_values($rows)
            : array_values(iterator_to_array($rows, false));
    }

    private function rowError(int $rowNumber, string $message): string
    {
        return (string) __('capell-url-manager::validation.csv_row_error', [
            'row' => $rowNumber,
            'message' => $message,
        ]);
    }
}
