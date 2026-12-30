<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Actions\Queue\ReadQueue;
use App\Modules\Booking\Support\InstantDesk;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * Every read of the line by an index (plan-WP-12, "Every real query and its index"). The table keeps each patient for ever and the runner
 * looks every 5 seconds, so a read from end to end is slow after a year and on no test. The statements are those the code really sends.
 */

it('never reads the line from end to end', function (): void {
    $this->clock = Q::boot();
    Queue::fake();
    BookingFixtures::shop();
    Q::shift(RosterFixtures::doctor(), RosterFixtures::doctor());
    [$user, $person] = BookingFixtures::signedUp();

    /** @var array<string, QueryExecuted> $sent */
    $sent = [];
    $isAsking = true;
    DB::listen(function (QueryExecuted $query) use (&$sent, &$isAsking): void {
        if ($isAsking && preg_match('/\bqueue_entries\b/', $query->sql) === 1 && preg_match('/^\s*(select|update|with)\b/i', $query->sql) === 1) {
            $sent[$query->sql] = $query;
        }
    });

    Q::tick();
    $booking = Q::paid(Q::unpaid($user, $person));
    Q::tick();
    $taken = DB::table('queue_entries')->where('status', 'offered')->value('offered_doctor_id');
    app(AcceptOffer::class)->handle(Q::login(Doctor::query()->findOrFail($taken)), Q::entry($booking)->id);
    app(ReadQueue::class)->handle($user, $person->id, $booking->id);
    [$other, $patient] = BookingFixtures::signedUp();
    $waiting = Q::paid(Q::unpaid($other, $patient));
    app(ReadQueue::class)->handle($other, $patient->id, $waiting->id);
    app(InstantDesk::class)->state(0, $user->id, $person->id);
    $this->clock->advance('40 minutes');
    Q::tick();

    $isAsking = false;
    DB::statement('SET LOCAL enable_seqscan = off');
    $slow = [];
    foreach ($sent as $sql => $query) {
        $plan = collect(DB::select('EXPLAIN '.$sql, $query->bindings))->pluck('QUERY PLAN')->implode("\n");
        if (str_contains($plan, 'Seq Scan on queue_entries')) {
            $slow[] = preg_replace('/\s+/', ' ', $sql);
        }
    }

    expect(count($sent))->toBeGreaterThan(12)->and($slow)->toBe([]);
});
