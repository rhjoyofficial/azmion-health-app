<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Booking\Events\BoardMoved;
use App\Modules\Booking\Events\QueueMoved;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\DutyPagesContract;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/*
 * The board of the shift (DC-19, plan-WP-19 decision 20): counts for a duty doctor (RL-07), names for the supervisor of the shift (RL-08),
 * and the form of a patient for the supervisor and the medical lead, with a written reason and a line in both logs.
 */

const BOARD = '/console/duty/board';

const FORM_WHY = 'The patient called and asks what they wrote.';

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->clock = Q::boot();
    [$this->one, $this->two] = [RosterFixtures::doctor(['DUT'], 'One'), RosterFixtures::doctor(['DUT'], 'Two')];
    $this->shift = Q::shift($this->one, $this->two);
    $this->leader = Duty::leader($this->shift);
    $this->lead = OfficeFixtures::office(['ML']);
    $this->board = function (User $user): array {
        app()->forgetScopedInstances();
        $props = Duty::page($user, BOARD, 'DutyBoardPage');
        expect(DutyPagesContract::mismatches('DutyBoardPage', $props))->toBe([]);

        return $props;
    };
    // The status of the answer, and the answer itself in $this->answer.
    $this->ask = function (User $user, Booking $booking, string $reason = FORM_WHY, bool $isLead = false): int {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($user, $isLead ? Surface::Admin : Surface::Console);
        $this->answer = $this->postJson(($isLead ? "/admin/bookings/{$booking->id}" : '/console/duty/queue/'.Q::entry($booking)->id).'/form', ['reason' => $reason]);

        return $this->answer->status();
    };
});

/** A form and a recording of this booking. */
function board_form(Booking $booking): string
{
    IntakeForm::factory()->create(['booking_id' => $booking->id]);
    $file = app(FileStore::class)->storeGenerated(ObjectPath::prescription((string) Str::uuid7(), 1), 'OggS sound of a cough', 'audio/ogg');
    VoiceNote::factory()->create(['booking_id' => $booking->id, 'file_id' => $file->id, 'duration_s' => 42]);

    return $file->id;
}

/** This login and the patient of the booking are two logins of one human: one phone number. */
function board_same_human(User $staff, Booking $booking): void
{
    $patient = User::query()->findOrFail($booking->booked_by_user_id);
    $patient->forceFill(['phone_enc' => '+8801799000111', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801799000111')])->save();
    PayFixtures::samePhone($staff, $patient);
}

it('gives a duty doctor counts and whether an offer waits, and nothing of anybody', function (): void {
    $first = Q::inLine();
    Q::inLine();
    Q::tick();
    $asked = Q::entry($first)->offered_doctor_id === $this->one->id ? $this->one : $this->two;
    $board = ($this->board)(Q::login($asked));

    expect($board)->toMatchArray(['shift' => ['id' => $this->shift->id, 'endsAt' => '2027-01-15T11:00:00Z'], 'counts' => ['waiting' => 0, 'offered' => 2, 'assigned' => 0, 'doctors' => 2],
        'hasOffer' => true, 'isSupervisor' => false, 'members' => [], 'rows' => [], 'lineUrl' => null, 'deskUrl' => '/console/duty'])
        ->and((string) json_encode($board))->not->toContain($first->id)->not->toContain($first->person_id)->not->toContain('Two')
        ->and(OfficeFixtures::reads(Q::login($asked)))->toBe([]);

    $this->clock->advance('30 seconds');
    expect(($this->board)(Q::login($asked))['hasOffer'])->toBeFalse();
});

it('names for the supervisor who is there and who waits with whom, and writes that they looked', function (): void {
    $booking = Q::inLine();
    Q::tick();
    $asked = Q::entry($booking)->offered_doctor_id === $this->one->id ? $this->one : $this->two;
    Q::taken($booking, $asked);
    $board = ($this->board)($this->leader);

    expect($board)->toMatchArray(['isSupervisor' => true, 'hasOffer' => false, 'lineUrl' => '/console/duty/queue', 'hasMore' => false])
        ->and($board['counts'])->toBe(['waiting' => 0, 'offered' => 0, 'assigned' => 1, 'doctors' => 2])
        ->and(array_column($board['members'], 'status', 'name'))->toBe(['Dr. One' => $asked->is($this->one) ? 'busy' : 'available', 'Dr. Two' => $asked->is($this->two) ? 'busy' : 'available'])
        ->and($board['rows'][0])->toMatchArray(['name' => DB::table('persons')->where('id', $booking->person_id)->value('display_name'), 'state' => 'assigned', 'formUrl' => '/console/duty/queue/'.Q::entry($booking)->id.'/form'])
        ->and(OfficeFixtures::reads($this->leader))->toBe([[$booking->person_id, 'staff_permission', 'SUP', $booking->id]]);
});

it('says that no shift runs, and is closed to everybody who is no doctor', function (): void {
    $off = RosterFixtures::doctor(['DUT'], 'Off Duty');
    Q::inLine();
    expect(($this->board)(Q::login($off)))->toMatchArray(['shift' => null, 'counts' => ['waiting' => 0, 'offered' => 0, 'assigned' => 0, 'doctors' => 0], 'isSupervisor' => false, 'rows' => [], 'members' => []]);
    $this->clock->set('2027-01-15 11:00:00');
    expect(($this->board)($this->leader))->toMatchArray(['shift' => null, 'isSupervisor' => false, 'rows' => []]);

    // A doctor with own patients alone has the page of their offers, and no shift on it.
    expect(($this->board)(RosterFixtures::login(RosterFixtures::doctor([], 'Own Patients'))))->toMatchArray(['shift' => null, 'isSupervisor' => false, 'rows' => [], 'members' => []]);
    OfficeFixtures::signIn($this->lead);
    expect(OfficeFixtures::visit(BOARD)->status())->toBeIn([302, 303, 403, 404]);
});

// ---- the live line of the shift ----

it('lets in who has a seat on this shift while it runs, and tells the others an id and no name', function (): void {
    $rule = Broadcast::driver()->getChannels()['duty-shifts.{shift}'];
    $joins = function (User $who, ?string $shift = null) use ($rule): array|false {
        app()->forgetScopedInstances();

        return $rule($who->refresh(), $shift ?? $this->shift->id);
    };
    $member = Q::login($this->one);
    expect($joins($member))->toBe(['id' => $this->one->id])->and($joins($this->leader))->toHaveKeys(['id'])->toHaveCount(1)
        ->and($joins($member, (string) Str::uuid7()))->toBeFalse()->and($joins($member, 'x'))->toBeFalse()
        ->and($joins(Q::login(RosterFixtures::doctor(['DUT'], 'Off Duty'))))->toBeFalse()
        ->and($joins($this->lead))->toBeFalse()->and($joins(BookingFixtures::signedUp()[0]))->toBeFalse();

    DB::table('duty_shifts')->where('id', $this->shift->id)->update(['published_at' => null, 'published_by' => null]);
    expect($joins($member))->toBeFalse();
    DB::table('duty_shifts')->where('id', $this->shift->id)->update(['published_at' => now(), 'published_by' => DB::table('users')->value('id')]);
    expect($joins($member))->not->toBeFalse();
    DB::table('doctors')->where('id', $this->one->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    expect($joins($member))->toBeFalse();

    // The end of the shift is the end of the right.
    $this->clock->set('2027-01-15 11:00:00');
    expect($joins($this->leader))->toBeFalse();
});

it('is told of each change in the line and of each switch, with an id and two counts', function (): void {
    Q::inLine();
    Event::fake([BoardMoved::class]);
    event(new QueueMoved((string) Str::uuid7()));
    event(new DutyStatusChanged((string) Str::uuid7(), 'available', 'away'));
    Event::assertDispatchedTimes(BoardMoved::class, 2);
    Event::assertDispatched(BoardMoved::class, fn (BoardMoved $news): bool => $news->broadcastOn()->name === "presence-duty-shifts.{$this->shift->id}"
        && $news->broadcastWith() === ['id' => $this->shift->id, 'waiting' => 1, 'doctors' => 2]);

    $this->clock->set('2027-01-15 11:00:00');
    event(new QueueMoved((string) Str::uuid7()));
    Event::assertDispatchedTimes(BoardMoved::class, 2);
});

// ---- the form, with a reason ----

it('gives the supervisor the form and the voice note after a reason, and writes both down first', function (): void {
    $booking = Q::inLine();
    board_form($booking);

    expect(($this->ask)($this->leader, $booking))->toBe(200)
        ->and((string) $this->answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(array_keys($this->answer->json()))->toBe(['questions', 'answers', 'voice'])
        ->and(DutyPagesContract::mismatches('FormAnswer', $this->answer->json()))->toBe([])
        ->and($this->answer->json('answers'))->not->toBe([])->and($this->answer->json('voice.seconds'))->toBe(42)
        ->and(OfficeFixtures::reads($this->leader))->toBe([[$booking->person_id, 'staff_permission', 'SUP', $booking->id]])
        ->and((array) DB::table('audit_logs')->where('action', 'booking.form_read')->sole(['actor_user_id', 'subject_id', 'reason']))
        ->toBe(['actor_user_id' => $this->leader->id, 'subject_id' => $booking->id, 'reason' => FORM_WHY]);
    expect(OfficeFixtures::visit($this->answer->json('voice.url'))->getStatusCode())->toBe(200)->and(OfficeFixtures::reads($this->leader))->toHaveCount(2);
});

it('gives the medical lead the form of any booking, also when it is over', function (): void {
    $booking = Q::inLine();
    board_form($booking);
    DB::table('queue_entries')->where('booking_id', $booking->id)->update(['status' => 'left', 'ended_at' => now()]);

    expect(($this->ask)($this->lead, $booking, isLead: true))->toBe(200)
        ->and(OfficeFixtures::reads($this->lead))->toBe([[$booking->person_id, 'staff_permission', 'ML', $booking->id]])
        ->and(OfficeFixtures::visit($this->answer->json('voice.url'))->getStatusCode())->toBe(200)
        ->and(($this->ask)($this->leader, $booking))->toBe(404);
    // The key alone, which every supervisor has, does not make a medical lead.
    app()->forgetScopedInstances();
    expect(app(BookingPolicy::class)->readFormAsLead($this->leader->refresh(), $booking)->allowed())->toBeFalse()
        ->and(app(BookingPolicy::class)->readFormAsLead($this->lead->refresh(), $booking)->allowed())->toBeTrue();
});

it('asks for a reason of twenty letters', function (string $reason): void {
    $booking = Q::inLine();
    board_form($booking);

    expect(($this->ask)($this->leader, $booking, $reason))->toBe(422)->and(($this->ask)($this->lead, $booking, $reason, true))->toBe(422)
        ->and(OfficeFixtures::reads())->toBe([])->and(DB::table('audit_logs')->where('action', 'booking.form_read')->count())->toBe(0);
})->with(['none' => [''], 'too short' => ['Because I must.'], 'spaces' => ['                              ']]);

it('is closed to', function (Closure $who, bool $isLead): void {
    $booking = Q::inLine();
    $file = board_form($booking);
    $user = $who->call($this, $booking);

    expect(($this->ask)($user, $booking, isLead: $isLead))->toBeIn([302, 303, 403, 404])->and($this->answer->json('answers'))->toBeNull();
    $link = app(FileStore::class)->link(StoredFile::query()->findOrFail($file), $isLead ? 'admin.booking-forms.voice-note' : 'console.duty.forms.voice-note');
    expect(OfficeFixtures::visit($link)->getStatusCode())->toBeIn([302, 303, 403, 404])
        ->and(OfficeFixtures::reads())->toBe([])->and(DB::table('audit_logs')->where('action', 'booking.form_read')->count())->toBe(0);
})->with([
    'a duty doctor of the shift' => [fn (): User => Q::login($this->one), false],
    'somebody who may supervise and sits on this shift as a duty doctor' => [function (): User {
        $both = RosterFixtures::doctor(['DUT', 'SUP'], 'Both');
        CalendarFixtures::seat($this->shift->id, $both->id);
        expect(($this->board)(Q::login($both)))->toMatchArray(['isSupervisor' => false, 'rows' => [], 'members' => []]);

        return Q::login($both);
    }, false],
    'a supervisor whose shift is over' => [function (): User {
        $this->clock->set('2027-01-15 11:00:00');

        return $this->leader;
    }, false],
    'a supervisor whose patient has left' => [function (Booking $booking): User {
        DB::table('queue_entries')->where('booking_id', $booking->id)->update(['status' => 'left', 'ended_at' => now()]);

        return $this->leader;
    }, false],
    'a supervisor who is the patient at home' => [function (Booking $booking): User {
        board_same_human($this->leader, $booking);

        return $this->leader;
    }, false],
    'a medical lead who is the patient at home' => [function (Booking $booking): User {
        board_same_human($this->lead, $booking);

        return $this->lead;
    }, true],
    'operations' => [fn (): User => OfficeFixtures::office(['OPS']), true],
    'an admin' => [fn (): User => OfficeFixtures::office(['ADM']), true],
]);
