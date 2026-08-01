<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class DeleteRedirectRuleAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly RedirectGraphMutationMutex $graphMutex,
    ) {}

    public function handle(RedirectRule $redirectRule): void
    {
        $this->graphMutex->run(function () use ($redirectRule): void {
            $redirectRule->delete();

            InvalidateRedirectRuleRuntimeCacheAction::run();
        });
    }
}
