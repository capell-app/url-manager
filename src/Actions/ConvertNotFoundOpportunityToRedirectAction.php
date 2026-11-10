<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\Core\Support\Permissions\SiteAccess;
use Capell\UrlManager\Data\ConvertNotFoundOpportunityData;
use Capell\UrlManager\Data\RedirectRuleData;
use Capell\UrlManager\Enums\NotFoundOpportunityStatus;
use Capell\UrlManager\Models\NotFoundOpportunity;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Turns a 404 opportunity into a redirect rule for the opportunity's site.
 *
 * An editor's request passes their SiteAccess: the opportunity must belong to a
 * site they may manage, and a site-less (install-wide) opportunity needs access
 * to every site. Only trusted system callers (console fixtures) omit it.
 *
 * @method static RedirectRule run(ConvertNotFoundOpportunityData $data, ?SiteAccess $access = null)
 */
final class ConvertNotFoundOpportunityToRedirectAction
{
    use AsFake;
    use AsObject;

    public function handle(ConvertNotFoundOpportunityData $data, ?SiteAccess $access = null): RedirectRule
    {
        /** @var NotFoundOpportunity|null $opportunity */
        $opportunity = NotFoundOpportunity::query()->find($data->opportunityId);

        throw_unless(
            $opportunity instanceof NotFoundOpportunity,
            InvalidArgumentException::class,
            __('capell-url-manager::validation.not_found_opportunity_missing'),
        );

        throw_if(
            $access instanceof SiteAccess && ! $this->mayManage($access, $opportunity),
            AuthorizationException::class,
            __('capell-url-manager::validation.site_not_authorised'),
        );

        $targetUrl = $data->targetUrl ?? $opportunity->suggested_target_url;

        throw_if(
            ! is_string($targetUrl) || trim($targetUrl) === '',
            InvalidArgumentException::class,
            __('capell-url-manager::validation.not_found_opportunity_target_required'),
        );

        $redirectRule = UpsertRedirectRuleAction::run(new RedirectRuleData(
            sourceUrl: $opportunity->source_url,
            targetUrl: $targetUrl,
            siteId: $opportunity->site_id,
            languageId: $opportunity->language_id,
            statusCode: $data->statusCode,
            status: $data->redirectStatus,
            preserveQuery: $data->preserveQuery,
            notes: $data->notes,
            createdByUserId: $data->createdByUserId,
        ));

        $opportunity->forceFill([
            'redirect_rule_id' => $redirectRule->getKey(),
            'suggested_target_url' => $targetUrl,
            'status' => NotFoundOpportunityStatus::Converted,
        ])->save();

        return $redirectRule;
    }

    private function mayManage(SiteAccess $access, NotFoundOpportunity $opportunity): bool
    {
        $siteId = $opportunity->site_id;

        return $siteId === null ? $access->isGlobal() : $access->canSiteId((int) $siteId);
    }
}
