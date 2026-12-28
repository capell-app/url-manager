<?php

declare(strict_types=1);

use Capell\UrlManager\Actions\InvalidateRedirectRuleRuntimeCacheAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('clears the redirects once their change is committed', function (): void {
    Cache::forever(InvalidateRedirectRuleRuntimeCacheAction::VERSION_KEY, 'before');
    $version = static fn (): mixed => Cache::get(InvalidateRedirectRuleRuntimeCacheAction::VERSION_KEY);

    DB::beginTransaction();
    InvalidateRedirectRuleRuntimeCacheAction::run();
    DB::rollBack();
    expect($version())->toBe('before');

    DB::transaction(static function () use ($version): void {
        InvalidateRedirectRuleRuntimeCacheAction::run();
        expect($version())->toBe('before');
    });
    expect($version())->not->toBe('before');
});
