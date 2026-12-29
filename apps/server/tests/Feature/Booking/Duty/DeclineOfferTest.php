<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Queue\DeclineOffer;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* The duty doctor says no (plan-WP-12 decision 38, threat T9). */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor(name: 'One');
    $this->shift = Q::shift($this->doctor);
    $this->booking = Q::inLine();
    Q::tick();
    $this->entry = Q::entry($this->booking);
    $this->login = Q::login($this->doctor);
});

it('puts the patient back into the line, asks the runner at once, and keeps the doctor there', function (): void {
    Event::fake([OfferChanged::class]);
    Queue::fake();
    $entered = $this->entry->entered_at;
    app(DeclineOffer::class)->handle($this->login, $this->entry->id);

    expect(Q::entry($this->booking))->status->toBe('waiting')->offered_doctor_id->toBeNull()->offer_expires_at->toBeNull()->offered_by->toBeNull()
        ->declined_doctor_ids->toBe([$this->doctor->id])->entered_at->toEqual($entered)
        ->and(Q::seat($this->shift, $this->doctor))->toBe('available')
        ->and(Q::state($this->booking))->toBe(['in_queue', 'waiting', null, 'waiting']);
    Event::assertDispatched(OfferChanged::class, fn (OfferChanged $event): bool => $event->broadcastOn()->name === "private-doctors.{$this->doctor->id}" && ! $event->broadcastWith()['open']);
    Queue::assertPushed(TickInstantQueueJob::class, 1);

    $audit = DB::table('audit_logs')->where('action', 'queue.offer_declined')->sole();
    expect($audit->subject_id)->toBe($this->entry->id)->and($audit->after)->toContain($this->doctor->id);
});

it('is not asked again for this patient, and the next doctor is', function (): void {
    $two = RosterFixtures::doctor(name: 'Two');
    Q::shift($two);
    app(DeclineOffer::class)->handle($this->login, $this->entry->id);
    Q::tick();
    expect(Q::entry($this->booking))->status->toBe('offered')->offered_doctor_id->toBe($two->id);

    app(DeclineOffer::class)->handle(Q::login($two), $this->entry->id);
    Q::tick();
    expect(Q::entry($this->booking))->status->toBe('waiting')->declined_doctor_ids->toBe([$this->doctor->id, $two->id]);
});

it('says nothing on a second press, and writes one line', function (): void {
    app(DeclineOffer::class)->handle($this->login, $this->entry->id);
    app(DeclineOffer::class)->handle($this->login, $this->entry->id);

    expect(Q::entry($this->booking)->declined_doctor_ids)->toBe([$this->doctor->id])
        ->and(DB::table('audit_logs')->where('action', 'queue.offer_declined')->count())->toBe(1);
});

it('keeps one line of a doctor who was asked again by hand and says no again', function (): void {
    app(DeclineOffer::class)->handle($this->login, $this->entry->id);
    DB::table('queue_entries')->where('id', $this->entry->id)->update(['status' => 'offered', 'offered_doctor_id' => $this->doctor->id, 'offer_expires_at' => now()->addSeconds(30)]);
    app(DeclineOffer::class)->handle($this->login, $this->entry->id);

    expect(Q::entry($this->booking))->status->toBe('waiting')->declined_doctor_ids->toBe([$this->doctor->id]);
});

it('refuses when the seconds were over and the offer moved on', function (): void {
    $this->clock->advance('31 seconds');
    Q::tick();
    expect(fn () => app(DeclineOffer::class)->handle($this->login, $this->entry->id))->toThrow(BookingProblem::class, 'offer_expired')
        ->and(Q::entry($this->booking)->declined_doctor_ids)->toBe([]);
});

it('refuses after the own yes, and the patient stays', function (): void {
    Q::taken($this->booking, $this->doctor);
    expect(fn () => app(DeclineOffer::class)->handle($this->login, $this->entry->id))->toThrow(BookingProblem::class, 'offer_expired')
        ->and(Q::state($this->booking)[1])->toBe('assigned')->and(Q::seat($this->shift, $this->doctor))->toBe('busy');
});

it('takes no answer for a colleague, and is a 404 for a doctor of no shift and an unknown id', function (): void {
    $colleague = RosterFixtures::doctor(name: 'Two');
    DB::table('duty_shift_members')->insert(['duty_shift_id' => $this->shift->id, 'doctor_id' => $colleague->id, 'role' => 'duty_doctor', 'availability' => 'available']);
    expect(fn () => app(DeclineOffer::class)->handle(Q::login($colleague), $this->entry->id))->toThrow(BookingProblem::class, 'offer_expired')
        ->and(Q::entry($this->booking)->offered_doctor_id)->toBe($this->doctor->id)
        ->and(fn () => app(DeclineOffer::class)->handle(Q::login(RosterFixtures::doctor()), $this->entry->id))->toThrow(NotFoundHttpException::class)
        ->and(fn () => app(DeclineOffer::class)->handle($this->login, $this->booking->id))->toThrow(NotFoundHttpException::class);
    [$patient] = BookingFixtures::signedUp();
    expect(fn () => app(DeclineOffer::class)->handle($patient, $this->entry->id))->toThrow(AuthorizationException::class);
});
