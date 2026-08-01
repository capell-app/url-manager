<?php

declare(strict_types=1);

namespace Capell\UrlManager\Data;

use Spatie\LaravelData\Data;

final class RedirectImportPlanData extends Data
{
    /**
     * @param  list<PlannedRedirectImportRowData>  $rows
     * @param  list<string>  $errors
     * @param  list<int>  $siteIds
     * @param  list<int>  $languageIds
     * @param  list<int>  $createRowNumbers
     * @param  list<int>  $updateRowNumbers
     * @param  list<int>  $conflictRowNumbers
     * @param  list<int>  $invalidRowNumbers
     */
    public function __construct(
        public readonly RedirectImportSourceData $source,
        public readonly array $rows,
        public readonly array $errors,
        public readonly string $sourceDigest,
        public readonly string $planDigest,
        public readonly array $siteIds,
        public readonly array $languageIds,
        public readonly array $createRowNumbers,
        public readonly array $updateRowNumbers,
        public readonly array $conflictRowNumbers,
        public readonly array $invalidRowNumbers,
        public readonly int $totalRows,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function digestPayload(): array
    {
        return [
            'source_digest' => $this->sourceDigest,
            'rows' => array_map(
                static fn (PlannedRedirectImportRowData $row): array => $row->digestPayload(),
                $this->rows,
            ),
            'errors' => $this->errors,
            'site_ids' => $this->siteIds,
            'language_ids' => $this->languageIds,
            'create_row_numbers' => $this->createRowNumbers,
            'update_row_numbers' => $this->updateRowNumbers,
            'conflict_row_numbers' => $this->conflictRowNumbers,
            'invalid_row_numbers' => $this->invalidRowNumbers,
            'total_rows' => $this->totalRows,
        ];
    }
}
