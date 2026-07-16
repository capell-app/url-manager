<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class InvalidateRedirectRuleRuntimeCacheAction
{
    use AsFake;
    use AsObject;

    public const string VERSION_KEY = 'capell-url-manager.redirects.runtime-cache-version';

    public function handle(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::uuid());
    }
}
