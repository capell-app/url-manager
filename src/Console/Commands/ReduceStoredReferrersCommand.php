<?php

declare(strict_types=1);

namespace Capell\UrlManager\Console\Commands;

use Capell\UrlManager\Actions\ReduceStoredReferrersAction;
use Illuminate\Console\Command;
use Override;

final class ReduceStoredReferrersCommand extends Command
{
    protected $signature = 'url-manager:reduce-referrers';

    protected $description = 'Reduce stored referrers to the referring page.';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('capell-url-manager::action.reduce_referrers_description');
    }

    public function handle(): int
    {
        $changed = ReduceStoredReferrersAction::run();

        $this->components->info((string) __('capell-url-manager::action.reduce_referrers_result', [
            'hits' => $changed['hits'],
            'opportunities' => $changed['opportunities'],
        ]));

        return self::SUCCESS;
    }
}
