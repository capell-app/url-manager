<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static list<array<string, mixed>> run(string $csv) */
final class ParseRedirectRulesCsvAction
{
    use AsFake;
    use AsObject;

    /**
     * @return list<array<string, mixed>>
     */
    public function handle(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');

        throw_if(
            $stream === false,
            InvalidArgumentException::class,
            __('capell-url-manager::validation.csv_temp_stream_failed'),
        );

        fwrite($stream, $csv);
        rewind($stream);

        $headers = fgetcsv($stream, escape: '');

        if ($headers === false) {
            fclose($stream);

            return [];
        }

        $normalizedHeaders = array_map(
            static fn (?string $header): string => trim((string) $header),
            $headers,
        );
        $rows = [];
        $escape = in_array('csv_encoding', $normalizedHeaders, true) ? '' : '\\';

        while (($values = fgetcsv($stream, escape: $escape)) !== false) {
            if ($values === [null]) {
                continue;
            }

            $row = [];

            foreach ($normalizedHeaders as $index => $header) {
                if ($header === '') {
                    continue;
                }

                $row[$header] = $values[$index] ?? null;
            }

            if (($row['csv_encoding'] ?? null) === 'spreadsheet-safe-v1') {
                foreach ($row as $key => $value) {
                    if (is_string($value) && str_starts_with($value, "'")) {
                        $row[$key] = substr($value, 1);
                    }
                }
                unset($row['csv_encoding']);
            }

            $rows[] = $row;
        }

        fclose($stream);

        return $rows;
    }
}
