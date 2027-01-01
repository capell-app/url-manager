<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/** @method static string run(array<string, mixed> $data, int $maxKilobytes = self::MAX_KILOBYTES) */
final class ResolveRedirectRulesCsvContentsAction
{
    use AsFake;
    use AsObject;

    /** The text is sent along with each step of the import window, and Livewire refuses more than 1 MB at a time. */
    public const int MAX_KILOBYTES = 512;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, int $maxKilobytes = self::MAX_KILOBYTES): string
    {
        $inlineContents = $data['csv_contents'] ?? null;

        if (is_string($inlineContents) && trim($inlineContents) !== '') {
            $this->ensureAllowedCsvSize(strlen($inlineContents), $maxKilobytes);

            return $inlineContents;
        }

        $token = $data['csv'] ?? null;

        if (! is_string($token)) {
            throw ValidationException::withMessages(['csv' => ['Invalid or expired redirect import upload.']]);
        }

        try {
            $path = BindRedirectRulesCsvUploadAction::consume($token);
            $disk = Storage::disk('local');
            throw_unless($disk->exists($path), RuntimeException::class, 'Invalid or expired redirect import upload.');
            $this->ensureAllowedCsvSize($disk->size($path), $maxKilobytes);

            $contents = $disk->get($path);

            throw_unless(is_string($contents), RuntimeException::class, 'Unable to read redirect import upload.');

            // Spreadsheets on Windows also save the letters of western Europe in this older form.
            return mb_check_encoding($contents, 'UTF-8') ? $contents : mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        } finally {
            if (isset($path) && str_starts_with($path, 'url-manager/redirect-imports/uploads/')) {
                Storage::disk('local')->delete($path);
            }
        }
    }

    private function ensureAllowedCsvSize(int $bytes, int $maxKilobytes): void
    {
        if ($maxKilobytes <= 0 || $bytes <= $maxKilobytes * 1024) {
            return;
        }

        throw ValidationException::withMessages([
            'csv' => [__('capell-url-manager::validation.import_file_too_large', ['max' => $maxKilobytes])],
        ]);
    }
}
