<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class InvalidateRedirectRuleRuntimeCacheAction
{
    use AsFake;
    use AsObject;

    public const string VERSION_KEY = 'capell-url-manager.redirects.runtime-cache-version';

    /** Once the change is committed: until then a visit would fill the new version with the old rules. */
    public function handle(): void
    {
        DB::afterCommit(static fn () => Cache::forever(self::VERSION_KEY, (string) Str::uuid()));
    }
}
