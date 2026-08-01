<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\RedirectImportReceiptData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static RedirectImportReceiptData run(RedirectImportReceiptData $receipt) */
final class RetryRedirectImportCacheInvalidationAction
{
    use AsFake;
    use AsObject;

    public function handle(RedirectImportReceiptData $receipt): RedirectImportReceiptData
    {
        if (! $receipt->runtimeCacheInvalidationPending) {
            return $receipt;
        }

        try {
            InvalidateRedirectRuleRuntimeCacheAction::run();
        } catch (Throwable) {
            return $receipt;
        }

        return new RedirectImportReceiptData(
            created: $receipt->created,
            updated: $receipt->updated,
            conflicts: $receipt->conflicts,
            sourceDigest: $receipt->sourceDigest,
            planDigest: $receipt->planDigest,
            runtimeCacheInvalidated: true,
            runtimeCacheInvalidationPending: false,
        );
    }
}
