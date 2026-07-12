<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final class InvalidateRedirectRuleRuntimeCacheAction
{
    use AsAction;

    public const string VERSION_KEY = 'capell-url-manager.redirects.runtime-cache-version';

    public function handle(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::uuid());
    }
}
