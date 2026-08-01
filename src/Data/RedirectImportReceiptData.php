<?php

declare(strict_types=1);

namespace Capell\UrlManager\Data;

use Spatie\LaravelData\Data;

final class RedirectImportReceiptData extends Data
{
    public function __construct(
        public readonly int $created,
        public readonly int $updated,
        public readonly int $conflicts,
        public readonly string $sourceDigest,
        public readonly string $planDigest,
        public readonly bool $runtimeCacheInvalidated = true,
        public readonly bool $runtimeCacheInvalidationPending = false,
    ) {}

    public function imported(): int
    {
        return $this->created + $this->updated;
    }
}
