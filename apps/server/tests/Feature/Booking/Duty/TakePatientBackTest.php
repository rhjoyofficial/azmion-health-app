<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Queue\TakePatientBack;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* What the supervisor does about a patient whose doctor said yes and nothing happened (plan-WP-12 decision 41). */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor(name: 'One');
    $this->shift = Q::shift($this->doctor);
    $this->leader = Duty::leader($this->shift);
    $this->booking = Q::inLine();
    Q::tick();
    $this->entry = Q::entry($this->booking);
    Q::taken($this->booking, $this->doctor);
});

it('puts the patient back into the line with the reason, and the doctor is away', function (): void {
    app(TakePatientBack::class)->intoTheLine($this->leader, $this->entry->id, Duty::REASON);

    expect(Q::state($this->booking))->toBe(['in_queue', 'waiting', null, 'waiting'])->and(Q::seat($this->shift, $this->doctor))->toBe('away')
        ->and(Q::entry($this->booking)->entered_at)->toEqual($this->entry->entered_at)
        ->and(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'in_queue')->orderByDesc('changed_at')->orderByDesc('id')->first())
        ->reason->toBe('supervisor')->changed_by->toBe($this->leader->id)
        ->and(DB::table('audit_logs')->where('action', 'booking.back_in_line')->sole()->reason)->toBe(Duty::REASON);
});

it('ends a consult that did not take place: everything goes back, and the doctor is free', function (): void {
    app(TakePatientBack::class)->notTakenPlace($this->leader, $this->entry->id, Duty::REASON);

    expect(Q::state($this->booking))->toBe(['cancelled', 'left', 'office_cancel 10000', 'cancelled'])->and(Q::seat($this->shift, $this->doctor))->toBe('available')
        ->and(DB::table('bookings')->where('id', $this->booking->id)->first(['cancelled_by', 'cancel_reason']))->toEqual((object) ['cancelled_by' => $this->leader->id, 'cancel_reason' => Duty::REASON])
        ->and(Q::told('booking.queue_ended'))->toBe(1);
});

it('refuses once the patient is not with a doctor any more', function (string $how, string $state): void {
    match ($state) {
        'waiting' => app(TakePatientBack::class)->intoTheLine($this->leader, $this->entry->id, Duty::REASON),
        'ended' => app(TakePatientBack::class)->notTakenPlace($this->leader, $this->entry->id, Duty::REASON),
        'in the call' => DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'in_call']),
    };
    $before = Q::state($this->booking);
    expect(fn () => app(TakePatientBack::class)->{$how}($this->leader, $this->entry->id, Duty::REASON))->toThrow(BookingProblem::class, 'not_waiting_any_more')
        ->and(Q::state($this->booking))->toBe($before);
})->with(['intoTheLine', 'notTakenPlace'])->with(['waiting', 'ended', 'in the call']);

it('gives no money back to the own side of the supervisor, and lets them put the patient back', function (): void {
    app(TakePatientBack::class)->notTakenPlace($this->leader, $this->entry->id, Duty::REASON);
    $own = Q::paid(Q::unpaid($this->leader, Person::query()->where('user_id', $this->leader->id)->first() ?? Person::factory()->create(['user_id' => $this->leader->id])));
    Q::tick();
    $entry = Q::entry($own);
    Q::taken($own, $this->doctor);
    app()->forgetScopedInstances();

    expect(fn () => app(TakePatientBack::class)->notTakenPlace($this->leader, $entry->id, Duty::REASON))->toThrow(BookingProblem::class, 'own_money')
        ->and(Q::state($own))->toBe(['assigned', 'assigned', null, 'waiting']);
    app(TakePatientBack::class)->intoTheLine($this->leader, $entry->id, Duty::REASON);
    expect(Q::state($own)[1])->toBe('waiting');
});

it('is a 404 for whoever supervises no shift that runs and for an unknown entry, and a refusal without the right', function (string $how): void {
    $try = fn (User $user, string $entryId) => fn () => app(TakePatientBack::class)->{$how}($user, $entryId, Duty::REASON);
    expect($try(Q::login(RosterFixtures::doctor(['SUP'])), $this->entry->id))->toThrow(NotFoundHttpException::class)
        ->and($try($this->leader, $this->booking->id))->toThrow(NotFoundHttpException::class)
        ->and($try(Q::login($this->doctor), $this->entry->id))->toThrow(AuthorizationException::class);
    DB::table('duty_shifts')->update(['ends_at' => '2027-01-15 05:59:00+00']);
    expect($try($this->leader, $this->entry->id))->toThrow(NotFoundHttpException::class);
})->with(['intoTheLine', 'notTakenPlace']);

it('takes the reason of the form, ten letters at least, and leads back to the line', function (): void {
    $url = Duty::LINE."/{$this->entry->id}";
    Duty::press($this->leader, "{$url}/back", ['reason' => 'short'], Duty::LINE)->assertSessionHasErrors('reason');
    expect(Q::state($this->booking)[1])->toBe('assigned');

    Duty::press($this->leader, "{$url}/back", ['reason' => Duty::REASON], Duty::LINE)->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect(Duty::LINE);
    Q::seats($this->shift, 'available');
    Duty::press($this->leader, "{$url}/offer", ['doctor_id' => $this->doctor->id, 'reason' => Duty::REASON], Duty::LINE)->assertSessionHasNoErrors()->assertRedirect(Duty::LINE);
    expect(Q::entry($this->booking)->status)->toBe('offered');
    Duty::press($this->leader, "{$url}/not-taken-place", ['reason' => Duty::REASON], Duty::LINE)->assertSessionHasErrors('form');
    expect(Q::entry($this->booking)->status)->toBe('offered');
});
