<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;
use App\Modules\Booking\Actions\NoShow\CheckNoShows;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\KeepTheLook;
use App\Modules\Calls\Actions\Room\LookAtRoom;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Models\CallParticipant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\CallScene;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RacePair;

/*
 * The races of the call of "a doctor now" (plan-WP-12b with plan-WP-16): the place in the line and the call move in one moment, on two
 * connections that commit, at READ COMMITTED and at REPEATABLE READ. The lock order is person, seat, booking, entry, consult.
 */

beforeEach(function (): void {
    // The roles are not what is raced, and this database holds none.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [BookingPermissions::OFFER_ANSWER];
        }
    });
    $this->pair = new RacePair;
    $this->scene = CallScene::lineInARace($this->pair);
    Exceptions::fake()->throwOnReport();
    $this->state = fn (): array => $this->pair->on(function (): array {
        $booking = Booking::query()->findOrFail($this->scene->bookingId);

        return [...Q::state($booking), Q::seat($this->scene->shift, $this->scene->doctor)];
    });
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

function call16_line_race_look(CallScene $scene): bool
{
    app()->forgetScopedInstances();
    app(KeepTheLook::class)->handle('main');

    return app(LookAtRoom::class)->handle($scene->session()->id);
}

function call16_line_race_run(CallScene $scene, int $seconds): void
{
    for ($left = $seconds; $left > 0; $left -= 15) {
        $scene->clock->advance('15 seconds');
        call16_line_race_look($scene);
    }
}

it('the doctor is seen in the second in which the patient would go to the next one, and only one of the two stands', function (string $level, bool $seenFirst): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        $scene->enter($scene->patient);
        call16_line_race_run($scene, 330);
        $scene->enter($scene->doctorLogin);
        // An old place: only the look decides.
        CallParticipant::query()->where('user_id', $scene->doctorLogin->id)->update(['token_at' => $scene->clock->now()->subHour()]);
        $scene->clock->advance('5 seconds');
    });
    $look = fn (): bool => app(LookAtRoom::class)->handle($scene->session()->id);
    $judge = function () use ($scene): string {
        app()->forgetScopedInstances();
        app(CheckNoShows::class)->handle();

        return $scene->bookingRow()->status;
    };
    $answer = $this->pair->raceThenAgain($level, $seenFirst ? $look : $judge, $seenFirst ? $judge : $look);

    expect($answer)->toBe(['waited' => true, 'value' => $seenFirst ? 'assigned' : true, 'error' => null])
        ->and(($this->state)())->toBe($seenFirst ? ['assigned', 'assigned', null, 'waiting', 'busy'] : ['in_queue', 'waiting', null, 'waiting', 'away'])
        ->and($this->pair->on(fn (): bool => $scene->place($scene->doctorLogin)->connected))->toBe($seenFirst);
})->with(RacePair::LEVELS)->with(['the look first' => true, 'the rule first' => false]);

it('the call begins in the second in which the supervisor takes the patient back, and only one of the two stands', function (string $level, bool $callFirst): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        $scene->enter($scene->doctorLogin);
        $scene->enter($scene->patient);
        call16_line_race_run($scene, 15);
        $scene->clock->advance('1 second');
    });
    $begin = function () use ($scene): bool {
        app()->forgetScopedInstances();
        app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId);

        return $scene->session()->gate_opened_at !== null;
    };
    $back = fn (): bool => app(PatientLine::class)->backInLine($scene->bookingId, 'supervisor', 30);
    $answer = $this->pair->raceThenAgain($level, $callFirst ? $begin : $back, $callFirst ? $back : $begin);

    expect($answer['waited'])->toBeTrue();
    if ($callFirst) {
        expect($answer['value'])->toBeFalse()->and($answer['error'])->toBeNull()->and(($this->state)())->toBe(['in_call', 'assigned', null, 'in_progress', 'busy']);
    } else {
        // The doctor pressed "Start" a moment too late: the gate stays shut, and nobody hears anybody.
        expect($answer['value'])->not->toBeTrue()->and(($this->state)())->toBe(['in_queue', 'waiting', null, 'waiting', 'away'])
            ->and($this->pair->on(fn (): bool => $scene->session()->gate_opened_at === null))->toBeTrue();
    }
})->with(RacePair::LEVELS)->with(['the call first' => true, 'the supervisor first' => false]);

it('"End" pressed twice in one moment ends the place in the line once and frees the seat once', function (string $level): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        $scene->enter($scene->doctorLogin);
        $scene->enter($scene->patient);
        call16_line_race_run($scene, 15);
        app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId);
        call16_line_race_run($scene, 330);
    });
    $end = function () use ($scene): void {
        app()->forgetScopedInstances();
        app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    };
    $answer = $this->pair->raceThenAgain($level, $end, $end);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and(($this->state)())->toBe(['completed', 'done', null, 'ended', 'available'])
        ->and($this->pair->on(fn (): int => DB::table('booking_status_history')->where('booking_id', $scene->bookingId)->where('to_status', 'completed')->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('the patient is taken back in the second in which their doctor presses "Start" or asks for a place, and neither stays', function (string $level, string $what): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        $scene->enter($scene->patient);
        call16_line_race_run($scene, 15);
        $scene->clock->advance('1 second');
    });
    $press = function () use ($scene, $what): void {
        app()->forgetScopedInstances();
        $what === 'start' ? app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId) : app(AskToken::class)->handle($scene->doctorLogin, $scene->consultId);
    };
    $answer = $this->pair->raceThenAgain($level, fn (): bool => app(PatientLine::class)->backInLine($scene->bookingId, 'supervisor', 30), $press);

    expect($answer['waited'])->toBeTrue()->and((string) $answer['error'])->toStartWith(NotFoundHttpException::class)
        ->and($this->pair->on(fn (): array => [$scene->session()->started_at, CallParticipant::query()->where('user_id', $scene->doctorLogin->id)->count()]))->toBe([null, 0]);
})->with(RacePair::LEVELS)->with(['start' => 'start', 'a place' => 'place']);

it('a doctor asks for a place and presses "Start" a moment before the patient is taken back, and both are taken away again', function (string $level): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        $scene->enter($scene->patient);
        call16_line_race_run($scene, 15);
        $scene->clock->advance('1 second');
    });
    $answer = $this->pair->raceThenAgain($level, function () use ($scene): void {
        app()->forgetScopedInstances();
        app(AskToken::class)->handle($scene->doctorLogin, $scene->consultId);
        app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId);
    }, fn (): bool => app(PatientLine::class)->backInLine($scene->bookingId, 'supervisor', 30));

    expect($answer)->toBe(['waited' => true, 'value' => true, 'error' => null])
        ->and($this->pair->on(fn (): array => [$scene->session()->started_at, $scene->place($scene->doctorLogin)->removed_reason]))->toBe([null, 'other_doctor']);
})->with(RacePair::LEVELS);
