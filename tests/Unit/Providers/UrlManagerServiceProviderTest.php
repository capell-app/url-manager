<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;

it('registers daily non-overlapping URL Manager retention pruning', function (): void {
    $schedule = new Schedule;
    app()->instance(Schedule::class, $schedule);

    app()->singletonIf(CapellPackageRegistry::class);
    CapellCore::forcePackageInstalled(UrlManagerServiceProvider::$packageName);
    app()->register(UrlManagerServiceProvider::class, force: true);

    $event = collect($schedule->events())
        ->first(static fn (mixed $scheduledEvent): bool => $scheduledEvent instanceof ScheduledEvent
            && str_contains((string) $scheduledEvent->command, 'url-manager:prune-hits'));

    expect($event)->toBeInstanceOf(ScheduledEvent::class)
        ->and($event?->expression)->toBe('0 0 * * *')
        ->and($event?->withoutOverlapping)->toBeTrue();
});
