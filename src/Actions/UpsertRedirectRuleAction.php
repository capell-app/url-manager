<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Models\RedirectRule;
use Capell\UrlManager\Support\Redirects\RedirectGraphMutationMutex;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static RedirectRule run(RedirectRuleData $data, bool $replaceExisting = true)
 */
final class UpsertRedirectRuleAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly RedirectGraphMutationMutex $graphMutex,
    ) {}

    /**
     * @param  bool  $replaceExisting  When false, a rule already stored for the same source, scope and match type is refused instead of overwritten. One that already leads to the same place is returned as it is.
     *
     * @throws ValidationException
     */
    public function handle(RedirectRuleData $data, bool $replaceExisting = true): RedirectRule
    {
        return $this->graphMutex->run(function () use ($data, $replaceExisting): RedirectRule {
            $prepared = PrepareRedirectRuleDataAction::run($data);

            if (! $replaceExisting) {
                $existing = RedirectRule::query()
                    ->where('site_scope_key', $data->siteId ?? 0)
                    ->where('language_scope_key', $data->languageId ?? 0)
                    ->where('source_hash', $this->hash($prepared->sourceUrl))
                    ->where('match_type', $data->matchType->value)
                    ->first();
                if ($existing?->target_url === $prepared->targetUrl) {
                    return $existing;
                }

                throw_if($existing !== null, ValidationException::withMessages([
                    'source_url' => __('capell-url-manager::validation.redirect_already_exists'),
                ]));
            }

            /** @var RedirectRule $redirectRule */
            $redirectRule = RedirectRule::query()->updateOrCreate(
                [
                    'site_scope_key' => $data->siteId ?? 0,
                    'language_scope_key' => $data->languageId ?? 0,
                    'source_hash' => $this->hash($prepared->sourceUrl),
                    'match_type' => $data->matchType->value,
                ],
                [
                    'site_id' => $data->siteId,
                    'language_id' => $data->languageId,
                    'source_url' => $prepared->sourceUrl,
                    'target_url' => $prepared->targetUrl,
                    'target_hash' => $this->hash($prepared->targetUrl),
                    'status_code' => $data->statusCode,
                    'status' => $data->status->value,
                    'priority' => $prepared->priority,
                    'preserve_query' => $data->preserveQuery,
                    'notes' => $data->notes,
                    'created_by_user_id' => $data->createdByUserId,
                ],
            );

            InvalidateRedirectRuleRuntimeCacheAction::run();

            return $redirectRule;
        });
    }

    private function hash(string $url): string
    {
        return hash('sha256', $url);
    }
}
