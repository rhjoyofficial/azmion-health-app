<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Actions\Notes\CorrectNote;
use App\Modules\DoctorPortal\Actions\Notes\SaveNote;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Prescriptions\Actions\CloseConsult;
use App\Modules\Prescriptions\Actions\CloseForDoctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalendarFixtures;
use Tests\Support\RacePair;
use Tests\Support\RxFixtures;

/*
 * Notes against notes and notes against the end of the consult (plan-WP-19, "Two at once"): two connections that commit, at READ COMMITTED
 * and at REPEATABLE READ.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
    $this->clock = TestClock::install(RxFixtures::databaseNow());
    [$this->doctor, $this->consult, $this->device, $this->office] = $this->pair->committed(function (): array {
        $doctorId = CalendarFixtures::doctor();
        $booking = Booking::factory()->create(['slot_id' => Slot::factory()->create(['doctor_id' => $doctorId])->id]);
        $consult = Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]);
        $consult->update(['status' => 'ended', 'ended_at' => app(Clock::class)->now(), 'service_outcome' => 'enough']);
        RxFixtures::ticked($consult);
        $doctor = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));

        return [$doctor, $consult->refresh(), (string) DeviceSession::factory()->create(['user_id' => $doctor->id])->getKey(), User::factory()->kind('staff')->create()];
    });
    $this->clock->advance('1 second');
    $this->as = function (User $user, ?string $device = null): void {
        auth()->setUser($user);
        app(AuditContext::class)->setDeviceSessionId($device);
    };
    $this->save = function (string $words, ?string $version = null): ?string {
        ($this->as)($this->doctor, $this->device);

        return app(SaveNote::class)->handle($this->doctor, $this->consult->id, ['subjective' => $words, 'objective' => '', 'assessment' => '', 'plan' => ''], $version)->version;
    };
    $this->close = function (): string {
        ($this->as)($this->doctor, $this->device);

        return (string) app(CloseConsult::class)->handle($this->doctor, $this->consult->id, 'no_prescription', 'The talk was enough for her')->closeKind;
    };
    $this->notes = fn (): array => $this->pair->on(fn (): array => ConsultNote::query()->where('consult_id', $this->consult->id)->orderBy('version_no')->get()->all());
});

afterEach(function (): void {
    $this->pair->down();
});

it('makes one note of a first save in two windows, and the second window hears that it is old', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->save)('One'), fn () => ($this->save)('Two'));

    expect($answer['waited'])->toBeTrue()->and($answer['value'])->toBeNull()->and($answer['error'])->toContain('stale_write')
        ->and(($this->notes)())->toHaveCount(1)
        ->and(($this->notes)()[0]->subjective_enc)->toBe('One');
})->with(RacePair::LEVELS);

it('signs what stood there when the consult is closed, and a late save hears it', function (string $level): void {
    $version = $this->pair->committed(fn () => ($this->save)('In time'));
    $answer = $this->pair->raceThenAgain($level, $this->close, fn () => ($this->save)('Too late', $version));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'closed'])
        ->and(($this->notes)()[0]->subjective_enc)->toBe('In time')
        ->and(($this->notes)()[0]->signed_at)->not->toBeNull();
})->with(RacePair::LEVELS);

it('signs the save that came a moment before the closing', function (string $level): void {
    $version = $this->pair->committed(fn () => ($this->save)('First'));
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->save)('Last words', $version), $this->close);

    expect($answer)->toBe(['waited' => true, 'value' => 'no_prescription', 'error' => null])
        ->and(($this->notes)()[0]->subjective_enc)->toBe('Last words')
        ->and(($this->notes)()[0]->signed_at)->not->toBeNull();
})->with(RacePair::LEVELS);

it('leaves the first words unsigned when they meet the closing by the office', function (string $level): void {
    $close = function (): string {
        ($this->as)($this->office);

        return (string) app(CloseForDoctor::class)->handle($this->office, $this->consult->id, 'The doctor is in hospital')->closeKind;
    };
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->save)('Words'), $close);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and(($this->notes)()[0]->signed_at)->toBeNull()
        ->and(($this->notes)()[0]->getAttribute('closed_unsigned_at'))->not->toBeNull();
})->with(RacePair::LEVELS);

it('makes one correction of two', function (string $level): void {
    $this->pair->committed(fn () => ($this->save)('In time'));
    $this->pair->committed($this->close);
    $version = $this->pair->on(fn () => ETag::of('consult_notes', ($this->notes)()[0]->id));
    $this->clock->advance('1 second');
    $correct = fn (string $words): Closure => function () use ($words, $version): ?int {
        ($this->as)($this->doctor, $this->device);

        return app(CorrectNote::class)->handle($this->doctor, $this->consult->id, ['subjective' => $words, 'objective' => '', 'assessment' => '', 'plan' => ''], 'A slip of the pen', $version)->versionNo;
    };
    $answer = $this->pair->raceThenAgain($level, $correct('One'), $correct('Two'));

    expect($answer['waited'])->toBeTrue()->and($answer['value'])->toBeNull()->and($answer['error'])->toContain('stale_write')
        ->and(($this->notes)())->toHaveCount(2)
        ->and(($this->notes)()[1]->subjective_enc)->toBe('One');
})->with(RacePair::LEVELS);
