<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\RedirectImportResultData;
use Capell\UrlManager\Data\RedirectImportSourceData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static RedirectImportResultData run(iterable<int, array<string, mixed>> $rows) */
final class PreviewRedirectRulesImportAction
{
    use AsFake;
    use AsObject;

    /** @param iterable<int, array<string, mixed>> $rows */
    public function handle(iterable $rows): RedirectImportResultData
    {
        $plan = BuildRedirectImportPlanAction::run(new RedirectImportSourceData($this->sourceRows($rows)));

        return new RedirectImportResultData(
            imported: $plan->totalRows - count($plan->invalidRowNumbers),
            skipped: count($plan->invalidRowNumbers),
            errors: $plan->errors,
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
}
