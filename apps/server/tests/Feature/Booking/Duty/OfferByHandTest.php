<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Actions\Queue\DeclineOffer;
use App\Modules\Booking\Actions\Queue\OfferByHand;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* The supervisor offers a patient to a doctor who is free (plan-WP-12 decision 40). */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
    [$this->one, $this->two] = [RosterFixtures::doctor(name: 'One'), RosterFixtures::doctor(name: 'Two')];
    $this->shift = Q::shift($this->one, $this->two);
    $this->leader = Duty::leader($this->shift);
    $this->booking = Q::inLine();
    $this->entry = Q::entry($this->booking);
});

function wp12b_g_offers(User $leader, string $entryId, Doctor $doctor): void
{
    app()->forgetScopedInstances();
    app(OfferByHand::class)->handle($leader, $entryId, $doctor->id, Duty::REASON);
}

/** This login buys "a doctor now" for somebody. A doctor's login is never a patient itself (persons.user_id). */
function wp12b_g_own(User $user): string
{
    return Q::entry(Q::paid(Q::unpaid($user, BookingFixtures::patient()[1])))->id;
}

it('gives the offer, and the yes of the doctor says who sent it', function (): void {
    Event::fake([OfferChanged::class]);
    wp12b_g_offers($this->leader, $this->entry->id, $this->two);

    expect(Q::entry($this->booking))->status->toBe('offered')->offered_doctor_id->toBe($this->two->id)->offered_by->toBe($this->leader->id)
        ->and((int) now()->diffInSeconds(Q::entry($this->booking)->offer_expires_at))->toBe(30);
    Event::assertDispatched(OfferChanged::class, fn (OfferChanged $event): bool => $event->broadcastOn()->name === "private-doctors.{$this->two->id}" && $event->broadcastWith()['open']);
    $audit = DB::table('audit_logs')->where('action', 'queue.offered_by_hand')->sole();
    expect($audit->reason)->toBe(Duty::REASON)->and($audit->subject_id)->toBe($this->entry->id)
        ->and("{$audit->before} {$audit->after}")->toContain($this->two->id)->not->toContain((string) Person::query()->whereKey($this->booking->person_id)->value('display_name'));

    app(AcceptOffer::class)->handle(Q::login($this->two), $this->entry->id);
    expect(Q::entry($this->booking))->status->toBe('assigned')->assigned_how->toBe('supervisor');
});

it('may ask a doctor again who said no', function (): void {
    wp12b_g_offers($this->leader, $this->entry->id, $this->one);
    app(DeclineOffer::class)->handle(Q::login($this->one), $this->entry->id);
    wp12b_g_offers($this->leader, $this->entry->id, $this->one);

    expect(Q::entry($this->booking))->status->toBe('offered')->offered_doctor_id->toBe($this->one->id);
});

it('refuses a doctor who is not free', function (string $why): void {
    match ($why) {
        'holds an offer' => wp12b_g_offers($this->leader, Q::entry(Q::inLine())->id, $this->two),
        'has a patient' => (function (): void {
            wp12b_g_offers($this->leader, $entryId = Q::entry(Q::inLine())->id, $this->two);
            app(AcceptOffer::class)->handle(Q::login($this->two), $entryId);
        })(),
        'on a break' => Q::seats($this->shift, 'away', $this->two),
        'switched off' => Q::seats($this->shift, 'off', $this->two),
        'registration over' => DB::table('doctors')->where('id', $this->two->id)->update(['credentials_valid_until' => '2027-01-14']),
        'on no shift' => $this->two = RosterFixtures::doctor(),
    };
    expect(fn () => wp12b_g_offers($this->leader, $this->entry->id, $this->two))->toThrow(BookingProblem::class, 'doctor_not_free')
        ->and(Q::entry($this->booking)->status)->toBe('waiting')
        ->and(DB::table('audit_logs')->where('action', 'queue.offered_by_hand')->where('subject_id', $this->entry->id)->count())->toBe(0);
})->with(['holds an offer', 'has a patient', 'on a break', 'switched off', 'registration over', 'on no shift']);

it('refuses a doctor on the side of the patient', function (): void {
    $entryId = wp12b_g_own(Q::login($this->two));
    expect(fn () => wp12b_g_offers($this->leader, $entryId, $this->two))->toThrow(BookingProblem::class, 'not_their_doctor');
    wp12b_g_offers($this->leader, $entryId, $this->one);
});

it('refuses for the own patient of the supervisor, with words of its own', function (): void {
    $entryId = wp12b_g_own($this->leader);
    try {
        wp12b_g_offers($this->leader, $entryId, $this->two);
        $this->fail('it was offered');
    } catch (BookingProblem $problem) {
        expect($problem->problem)->toBe('own_money')->and($problem->words())->toBe(__('duty_desk.errors.own_patient'))->not->toBe('duty_desk.errors.own_patient');
    }
});

it('refuses a patient who does not wait any more', function (string $state): void {
    if ($state === 'left') {
        DB::table('queue_entries')->where('id', $this->entry->id)->update(['status' => 'left', 'ended_at' => now()]);
    } else {
        wp12b_g_offers($this->leader, $this->entry->id, $this->one);
        if ($state === 'assigned') {
            app(AcceptOffer::class)->handle(Q::login($this->one), $this->entry->id);
        }
    }
    expect(fn () => wp12b_g_offers($this->leader, $this->entry->id, $this->two))->toThrow(BookingProblem::class, 'not_waiting_any_more');
})->with(['left', 'offered', 'assigned']);

it('is a 404 for whoever supervises no shift that runs, and a refusal without the right', function (string $who): void {
    $user = match ($who) {
        'a supervisor of no shift' => Q::login(RosterFixtures::doctor(['SUP'])),
        'after the shift' => (function (): User {
            DB::table('duty_shifts')->update(['ends_at' => '2027-01-15 05:59:00+00']);

            return $this->leader;
        })(),
        'taken off the shift' => (function (): User {
            DB::table('duty_shift_members')->where('role', 'supervisor')->update(['checked_out_at' => now()]);

            return $this->leader;
        })(),
        'suspended' => (function (): User {
            DB::table('doctors')->where('user_id', $this->leader->id)->update(['status' => 'suspended', 'is_bookable' => false]);

            return $this->leader;
        })(),
    };
    expect(fn () => wp12b_g_offers($user, $this->entry->id, $this->two))->toThrow(NotFoundHttpException::class);
})->with(['a supervisor of no shift', 'after the shift', 'taken off the shift', 'suspended']);

it('is a refusal for a duty doctor, and a 404 for an unknown entry', function (): void {
    expect(fn () => wp12b_g_offers(Q::login($this->one), $this->entry->id, $this->two))->toThrow(AuthorizationException::class)
        ->and(fn () => wp12b_g_offers($this->leader, $this->booking->id, $this->two))->toThrow(NotFoundHttpException::class);
});
