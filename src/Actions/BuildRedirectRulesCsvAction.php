<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static string run(?int $siteId = null, ?int $languageId = null) */
final class BuildRedirectRulesCsvAction
{
    use AsFake;
    use AsObject;

    public function handle(?int $siteId = null, ?int $languageId = null): string
    {
        $rows = ExportRedirectRulesAction::run($siteId, $languageId);
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return '';
        }

        fputcsv($stream, array_map(self::csvValue(...), [
            'source_url',
            'target_url',
            'site_id',
            'language_id',
            'status_code',
            'match_type',
            'status',
            'priority',
            'preserve_query',
            'notes',
            'csv_encoding',
        ]), escape: '');

        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::csvValue(...), [
                $row['source_url'],
                $row['target_url'],
                $row['site_id'],
                $row['language_id'],
                $row['status_code'],
                $row['match_type'],
                $row['status'],
                $row['priority'],
                $row['preserve_query'] ? '1' : '0',
                $row['notes'],
                'spreadsheet-safe-v1',
            ]), escape: '');
        }

        rewind($stream);

        $contents = stream_get_contents($stream);
        fclose($stream);

        return is_string($contents) ? $contents : '';
    }

    private static function csvValue(string|int|float|bool|null $value): string|int|float|bool|null
    {
        // Encode only at the spreadsheet boundary; retain scalar numbers and storage values.
        return is_string($value) && (str_starts_with($value, "'") || preg_match('/^(?:[\x00-\x20]*[=+\-@]|[\x00-\x1f])/', $value) === 1)
            ? "'" . $value
            : $value;
    }
}
