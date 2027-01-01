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

    /** What a spreadsheet writes before the text of a UTF-8 file. */
    private const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * Reads comma-separated text, and what spreadsheets make of it: semicolons in countries that write a decimal
     * comma, and tabs when cells are copied and pasted.
     *
     * @return list<array<string, mixed>>
     */
    public function handle(string $csv): array
    {
        if (str_starts_with($csv, self::BYTE_ORDER_MARK)) {
            $csv = substr($csv, strlen(self::BYTE_ORDER_MARK));
        }

        $separator = $this->separator($csv);
        $stream = fopen('php://temp', 'r+');

        throw_if(
            $stream === false,
            InvalidArgumentException::class,
            __('capell-url-manager::validation.csv_temp_stream_failed'),
        );

        fwrite($stream, $csv);
        rewind($stream);

        $headers = fgetcsv($stream, separator: $separator, escape: '');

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

        while (($values = fgetcsv($stream, separator: $separator, escape: $escape)) !== false) {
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

    /** The one the line of column names is written with; none of those names has any of the three in it. */
    private function separator(string $csv): string
    {
        $headerLine = substr($csv, 0, strcspn($csv, "\r\n"));
        $separator = ',';

        foreach ([';', "\t"] as $candidate) {
            if (substr_count($headerLine, $candidate) > substr_count($headerLine, $separator)) {
                $separator = $candidate;
            }
        }

        return $separator;
    }
}
