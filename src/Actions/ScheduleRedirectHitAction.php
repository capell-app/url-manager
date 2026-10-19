<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Foundation\Application;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static void run(RedirectRule|int $redirectRule, string $sourceUrl, ?string $refererUrl = null, ?string $userAgent = null, ?string $ipAddress = null)
 */
final class ScheduleRedirectHitAction
{
    use AsFake;
    use AsObject;

    public function handle(RedirectRule|int $redirectRule, string $sourceUrl, ?string $refererUrl = null, ?string $userAgent = null, ?string $ipAddress = null): void
    {
        $record = static function () use ($redirectRule, $sourceUrl, $refererUrl, $userAgent, $ipAddress): void {
            // Keep the ID lookup off the response path when hit work is deferred.
            $rule = $redirectRule instanceof RedirectRule ? $redirectRule : RedirectRule::query()->find($redirectRule);
            // A concurrently deleted rule must not turn a resolved redirect into a 500.
            if (! $rule instanceof RedirectRule) {
                return;
            }

            if ((bool) config('capell-url-manager.hit_recording.queue', false)) {
                RecordRedirectHitAction::dispatch($rule, $sourceUrl, $refererUrl, $userAgent, $ipAddress);

                return;
            }

            RecordRedirectHitAction::run($rule, $sourceUrl, $refererUrl, $userAgent, $ipAddress);
        };

        if ((bool) config('capell-url-manager.hit_recording.defer', true) && app() instanceof Application) {
            app()->terminating($record);

            return;
        }

        $record();
        if ($redirectRule instanceof RedirectRule) {
            $redirectRule->refresh();
        }
    }
}
