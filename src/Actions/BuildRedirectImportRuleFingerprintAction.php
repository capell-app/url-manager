<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Models\RedirectRule;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static string run(RedirectRule $redirectRule) */
final class BuildRedirectImportRuleFingerprintAction
{
    use AsFake;
    use AsObject;

    public function handle(RedirectRule $redirectRule): string
    {
        return BuildRedirectImportPayloadDigestAction::run([
            'id' => $redirectRule->getKey(),
            'site_id' => $redirectRule->site_id,
            'language_id' => $redirectRule->language_id,
            'source_url' => $redirectRule->source_url,
            'target_url' => $redirectRule->target_url,
            'status_code' => $redirectRule->status_code,
            'match_type' => $redirectRule->match_type->value,
            'status' => $redirectRule->status->value,
            'priority' => $redirectRule->priority,
            'preserve_query' => $redirectRule->preserve_query,
            'notes' => $redirectRule->notes,
            'created_by_user_id' => $redirectRule->created_by_user_id,
        ]);
    }
}
