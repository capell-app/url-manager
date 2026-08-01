<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Enums\RedirectRuleStatus;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SetRedirectRuleStatusAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly RedirectGraphMutationMutex $graphMutex,
    ) {}

    /**
     * @param  RedirectRule|Collection<int, RedirectRule>  $redirectRules
     */
    public function handle(RedirectRule|Collection $redirectRules, RedirectRuleStatus $status): int
    {
        return $this->graphMutex->run(function () use ($redirectRules, $status): int {
            $collection = $redirectRules instanceof RedirectRule ? collect([$redirectRules]) : $redirectRules;
            $updated = 0;

            $collection
                ->filter(fn (RedirectRule $redirectRule): bool => $redirectRule->status !== $status)
                ->each(function (RedirectRule $redirectRule) use ($status, &$updated): void {
                    $redirectRule->forceFill(['status' => $status->value])->save();
                    $updated++;
                });

            if ($updated > 0) {
                InvalidateRedirectRuleRuntimeCacheAction::run();
            }

            return $updated;
        });
    }
}
