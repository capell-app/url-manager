<?php

declare(strict_types=1);

namespace Capell\UrlManager\Fixtures;

use Capell\ScreenshotFixtures\FixtureState;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class AssertUrlManagerScreenshotEnvironmentAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        $application = getenv('CAPELL_SCREENSHOT_APP_PATH');
        $captureEmail = getenv('CAPELL_SCREENSHOT_ADMIN_EMAIL') ?: (getenv('CAPELL_ADMIN_EMAIL') ?: 'admin@example.com');
        abort_unless(app()->environment(['local', 'testing'])
            && getenv('CAPELL_SCREENSHOT_FIXTURE') === 'record-state'
            && is_string($application)
            && realpath($application) === realpath(base_path())
            && (class_exists(FixtureState::class) && FixtureState::isDisposableApplication(realpath(base_path())))
            && auth()->check() && data_get(auth()->user(), 'email') === $captureEmail, 403);

        FixtureState::boot();
    }
}
