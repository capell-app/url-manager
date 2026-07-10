<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class BindRedirectRulesCsvUploadAction
{
    use AsAction;

    public const string STAGING_DIRECTORY = 'url-manager/redirect-imports/staged';

    private const string UPLOAD_DIRECTORY = 'url-manager/redirect-imports/uploads';

    private const int TOKEN_TTL_SECONDS = 1800;

    public static function consume(string $token): string
    {
        throw_unless(Str::isUuid($token), RuntimeException::class, 'Invalid or expired redirect import upload.');

        $action = new self;
        $lock = Cache::lock($action->cacheKey($token), 10);

        try {
            throw_unless($lock->get(), RuntimeException::class, 'Invalid or expired redirect import upload.');
            $upload = Cache::pull($action->cacheKey($token));
        } finally {
            optional($lock)->release();
        }

        $path = is_array($upload) ? $upload['path'] ?? null : null;
        throw_unless(is_array($upload) && ($upload['actor_session'] ?? null) === $action->actorSessionHash() && is_string($path) && $action->isOwnedPath($path), RuntimeException::class, 'Invalid or expired redirect import upload.');

        return $path;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function handle(array $data): array
    {
        $path = $this->pathFrom($data['csv'] ?? null);
        throw_unless($this->isStagedPath($path), RuntimeException::class, 'Invalid or expired redirect import upload.');

        $disk = Storage::disk('local');
        throw_unless($disk->exists($path), RuntimeException::class, 'Invalid or expired redirect import upload.');

        $token = (string) Str::uuid();
        $boundPath = self::UPLOAD_DIRECTORY . '/' . $this->actorSessionHash() . '/' . $token . '.csv';
        throw_unless($disk->move($path, $boundPath), RuntimeException::class, 'Unable to secure the uploaded redirect import.');

        Cache::put($this->cacheKey($token), [
            'actor_session' => $this->actorSessionHash(),
            'path' => $boundPath,
        ], now()->addSeconds(self::TOKEN_TTL_SECONDS));

        $data['csv'] = $token;

        return $data;
    }

    private function actorSessionHash(): string
    {
        return hash_hmac('sha256', (string) auth()->id() . '|' . session()->getId(), (string) config('app.key'));
    }

    private function cacheKey(string $token): string
    {
        return 'url-manager:redirect-import:' . $token;
    }

    private function isStagedPath(string $path): bool
    {
        return str_starts_with($path, self::STAGING_DIRECTORY . '/') && ! str_contains($path, '..');
    }

    private function isOwnedPath(string $path): bool
    {
        return str_starts_with($path, self::UPLOAD_DIRECTORY . '/' . $this->actorSessionHash() . '/') && ! str_contains($path, '..');
    }

    private function pathFrom(mixed $value): string
    {
        return is_array($value) ? (string) array_values($value)[0] : (string) $value;
    }
}
