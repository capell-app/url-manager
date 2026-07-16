<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildRedirectRulesCsvTemplateAction
{
    use AsFake;
    use AsObject;

    public function handle(): string
    {
        return implode(',', [
            'source_url',
            'target_url',
            'site_id',
            'language_id',
            'status_code',
            'match_type',
            'status',
            'priority',
            'preserve_query',
            'notes',
        ]) . PHP_EOL;
    }
}
