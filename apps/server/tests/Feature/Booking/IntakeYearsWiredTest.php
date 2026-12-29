<?php

declare(strict_types=1);

use App\Modules\Booking\Jobs\PurgeIntakeAfterYearsJob;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/* plan-WP-12 decision 48: the forms and recordings whose years are over go every night, by themselves. */

it('looks for forms and recordings past their years once a day at 04:25 Dhaka, one run at a time', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => $event->description === PurgeIntakeAfterYearsJob::class));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('25 4 * * *')
        ->and((string) $events[0]->timezone)->toBe('Asia/Dhaka')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});

it('has that minute for itself, but for what runs every few minutes', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 04:25:07', 'Asia/Dhaka'));

    $others = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => ! str_starts_with($event->expression, '*') && $event->isDue(app()))
        ->map(fn (Event $event): string => (string) ($event->description ?? $event->command));

    expect($others->values()->all())->toBe([PurgeIntakeAfterYearsJob::class]);
});
