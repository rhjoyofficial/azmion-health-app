<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Jobs\NoShowCheckJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IndexPlan;
use Tests\Support\NoShowFixtures as N;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/* The clock behind the no-show, and its two questions to the database (plan-WP-12, Q10). */

it('looks every minute, on the queue where nothing stands before it, one at a time', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn ($one): bool => $one->description === NoShowCheckJob::class);
    expect([$event->expression, $event->withoutOverlapping])->toBe(['* * * * *', true])
        ->and((new NoShowCheckJob)->queue)->toBe(QueueName::Critical->value);
});

it('ends what is to be ended when it runs', function (): void {
    Queue::fake();
    $clock = Q::boot();
    $doctor = RosterFixtures::doctor();
    Q::shift($doctor);
    $booking = Q::inLine();
    Q::tick();
    Q::taken($booking, $doctor);
    N::presence(Presence::PatientMissing);
    $clock->advance('10 minutes');
    app()->call([new NoShowCheckJob, 'handle']);
    expect(Q::state($booking)[0])->toBe('no_show_patient');
});

it('reads an index for both questions and never a whole table', function (): void {
    Queue::fake();
    Q::boot();
    DB::enableQueryLog();
    N::check();
    $asked = DB::getQueryLog();
    DB::disableQueryLog();
    foreach (['/^select \S+ from "bookings"/i' => ['bookings_noshow_index', 'bookings_office_index'], '/^select \S+ from "queue_entries"/i' => ['queue_entries_assigned_index']] as $question => $indexes) {
        $mine = array_values(array_filter($asked, fn (array $one): bool => preg_match($question, trim($one['query'])) === 1));
        expect($mine)->toHaveCount(1);
        $plan = IndexPlan::of($mine[0]['query'], $mine[0]['bindings']);
        expect(collect($indexes)->contains(fn (string $name): bool => str_contains($plan, $name)))->toBeTrue($plan)->and($plan)->not->toContain('Seq Scan on queue_entries');
    }
});
