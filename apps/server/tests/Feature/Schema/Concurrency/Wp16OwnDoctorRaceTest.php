<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Models\User;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\OpenGate;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Enums\GateReason;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\CallProblem;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\MyBookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RacePair;

/*
 * The doctor accepts the care of their own patient in the second in which the call opens or the patient is given to them (plan-WP-12
 * decision 50, plan-WP-16): two connections that commit, the real accept, at READ COMMITTED and at REPEATABLE READ.
 */

beforeEach(function (): void {
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR, AccountPermissions::FAMILY, BookingPermissions::OFFER_ANSWER];
        }
    });
    $this->pair = new RacePair;
    $this->pair->committed(fn () => (new NotificationTemplateSeeder)->run());
    Exceptions::fake()->throwOnReport();
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

/** The doctor has a login as a patient and was asked to care for this one. @return Closure(): string the accept */
function own16_race_accept(RacePair $pair, CallScene $scene): Closure
{
    [$carer, $invitation] = $pair->committed(function () use ($scene): array {
        [$carer] = BookingFixtures::patient();
        $number = '+8801812345679';
        $carer->forceFill(['phone_enc' => $number, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $number)])->save();
        $scene->doctorIsAlso($carer);
        $id = (string) Str::uuid7();
        AccountInvitation::factory()->create(['id' => $id, 'kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $scene->person->id, 'scopes' => ['bookings'],
            'invited_by' => $scene->patient->id, 'phone_hash' => $carer->phone_hash, 'phone_last3' => substr($number, -3), 'invite_code_hash' => InviteCodeMac::of($id, '123456')]);

        return [$carer, $id];
    });

    return function () use ($carer, $invitation): string {
        app()->forgetScopedInstances();

        return app(AcceptInvitation::class)->handle($carer, $invitation, '123456', [], [])->status;
    };
}

/** @return Closure(): string the word of the refusal: what was called off stays written, so nothing may be thrown through the transaction of the race */
function own16_race_open(CallScene $scene, string $what): Closure
{
    return function () use ($scene, $what): string {
        app()->forgetScopedInstances();
        try {
            $what === 'start' ? app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId) : app(AskToken::class)->handle($scene->patient, $scene->consultId);
        } catch (CallProblem $e) {
            return $e->problem;
        }

        return 'open';
    };
}

it('the care is accepted first: no place and no "Start", and everything goes back once', function (string $level, string $what): void {
    $scene = CallScene::inARace($this->pair);
    $this->pair->committed(function () use ($scene): void {
        $scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $scene->enter($scene->doctorLogin);
    });
    $answer = $this->pair->raceThenAgain($level, own16_race_accept($this->pair, $scene), own16_race_open($scene, $what));

    expect($answer)->toBe(['waited' => true, 'value' => 'cannot_take_place', 'error' => null])
        ->and($this->pair->on(fn (): array => array_slice($scene->state(), 0, 3)))->toBe(['cancelled', null, 'cancelled'])
        ->and($this->pair->on(fn (): array => array_slice(MyBookingFixtures::debt($scene->bookingId), 0, 2)))->toBe([10000, 'call_not_started'])
        ->and($this->pair->on(fn (): int => DB::table('booking_status_history')->where('booking_id', $scene->bookingId)->where('to_status', 'cancelled')->count()))->toBe(1);
})->with(RacePair::LEVELS)->with(['a place' => 'place', 'start' => 'start']);

it('"Start" comes first and the care right after it: whoever asks for the next place before the call began still gets none', function (string $level): void {
    $scene = CallScene::inARace($this->pair);
    $this->pair->committed(function () use ($scene): void {
        $scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $scene->enter($scene->doctorLogin);
    });
    $answer = $this->pair->raceThenAgain($level, own16_race_open($scene, 'start'), own16_race_accept($this->pair, $scene));
    expect($answer)->toBe(['waited' => true, 'value' => 'accepted', 'error' => null]);

    expect($this->pair->committed(own16_race_open($scene, 'place')))->toBe('cannot_take_place')
        ->and($this->pair->on(fn (): int => CallParticipant::query()->where('user_id', $scene->patient->id)->count()))->toBe(0);
})->with(RacePair::LEVELS);

it('the care is accepted in the second in which the gate opens: whoever comes first stands, and a call that has begun goes on', function (string $level, bool $careFirst): void {
    $scene = CallScene::inARace($this->pair);
    $this->pair->committed(function () use ($scene): void {
        $scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $scene->enter($scene->doctorLogin);
        $scene->enter($scene->patient);
        // "Start" was pressed and both were seen a moment ago; the next look opens the gate.
        CallSession::query()->update(['started_at' => $scene->clock->now()]);
        CallParticipant::query()->where('call_session_id', $scene->session()->id)->update(['connected' => true, 'seen_at' => $scene->clock->now(), 'joined_at' => $scene->clock->now()]);
    });
    $care = own16_race_accept($this->pair, $scene);
    $gate = function () use ($scene): bool {
        app()->forgetScopedInstances();

        return app(OpenGate::class)->handle($scene->consultId, GateReason::Practice);
    };
    $answer = $this->pair->raceThenAgain($level, $careFirst ? $care : $gate, $careFirst ? $gate : $care);

    expect($answer)->toBe(['waited' => true, 'value' => $careFirst ? false : 'accepted', 'error' => null])
        ->and($this->pair->on(fn (): array => array_slice($scene->state(), 0, 3)))->toBe($careFirst ? ['cancelled', null, 'cancelled'] : ['in_progress', null, 'in_call'])
        ->and($this->pair->on(fn (): array => array_slice(MyBookingFixtures::debt($scene->bookingId), 0, 2)))->toBe($careFirst ? [10000, 'call_not_started'] : [null, null])
        ->and($this->pair->on(fn (): array => [$scene->session()->gate_opened_at === null, $scene->session()->ended_at === null]))->toBe($careFirst ? [true, false] : [false, true]);
})->with(RacePair::LEVELS)->with(['the care first' => true, 'the gate first' => false]);

it('the care is accepted in the second in which the doctor takes the patient out of the line: they do not get them', function (string $level): void {
    $scene = CallScene::lineInARace($this->pair, taken: false);
    $accept = own16_race_accept($this->pair, $scene);
    $take = function () use ($scene): string {
        app()->forgetScopedInstances();

        return app(AcceptOffer::class)->handle($scene->doctorLogin, Q::entry($scene->bookingRow())->id)->status;
    };
    $answer = $this->pair->raceThenAgain($level, $accept, $take);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'offer_expired'])
        ->and($this->pair->on(fn (): array => Q::state($scene->bookingRow())))->toBe(['in_queue', 'offered', null, 'waiting']);
})->with(RacePair::LEVELS);
