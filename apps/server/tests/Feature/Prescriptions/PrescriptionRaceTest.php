<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\Actions\SignOutOtherDevices;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Payments\Contracts\RefundDoor;
use App\Modules\Prescriptions\Actions\CancelPrescription;
use App\Modules\Prescriptions\Actions\CloseConsult;
use App\Modules\Prescriptions\Actions\CloseForDoctor;
use App\Modules\Prescriptions\Actions\Drafts\PreviewPrescription;
use App\Modules\Prescriptions\Actions\Drafts\SaveDraft;
use App\Modules\Prescriptions\Actions\Medicines\ForbidContent;
use App\Modules\Prescriptions\Actions\Paper\MakePaper;
use App\Modules\Prescriptions\Actions\SignPrescription;
use App\Modules\Prescriptions\Actions\StartChange;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\SavedDraft;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures;
use Tests\Support\RacePair;
use Tests\Support\RxFixtures;

/*
 * The races of a prescription (plan-WP-17, "Races", R1 to R8 and R11 to R15): two connections that commit, both orders, at READ COMMITTED
 * and at REPEATABLE READ, ordered by what the database says and never by a pause.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
    // The database looks at its own clock when somebody signs.
    $this->clock = TestClock::install(RxFixtures::databaseNow());
    [$this->doctor, $this->consult, $this->device, $this->office, $this->medicine] = $this->pair->committed(function (): array {
        RxFixtures::rules(['paracetamol']);
        IngredientFactory::named('paracetamol');
        $doctorId = CalendarFixtures::doctor();
        $booking = Booking::factory()->create(['slot_id' => Slot::factory()->create(['doctor_id' => $doctorId])->id]);
        $consult = Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]);
        $consult->update(['status' => 'ended', 'ended_at' => app(Clock::class)->now(), 'service_outcome' => 'enough']);
        RxFixtures::ticked($consult);
        $doctor = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));
        $device = DeviceSession::factory()->create(['user_id' => $doctor->id]);

        return [$doctor, $consult->refresh(), (string) $device->getKey(), User::factory()->kind('staff')->create(), RxFixtures::lineInput()['medicineId']];
    });
    $this->clock->advance('1 second');

    // Whose hands are on the keyboard: the children have no session of their own.
    $this->as = function (User $user, ?string $device = null): void {
        auth()->setUser($user);
        app(AuditContext::class)->setDeviceSessionId($device);
    };
    $this->save = function (?string $version = null, string $diagnosis = 'Fever'): SavedDraft {
        ($this->as)($this->doctor, $this->device);
        $draft = RxFixtures::draftInput([RxFixtures::lineInput(over: ['medicineId' => $this->medicine])], $version, ['diagnosis' => $diagnosis]);
        unset($draft['version']);

        return app(SaveDraft::class)->handle($this->doctor, $this->consult->id, $draft, $version);
    };
    // A saved draft with the hash its preview shows.
    $this->ready = function (): string {
        $version = $this->pair->committed(fn (): string => rx_race_version(($this->save)()));
        $this->hash = $this->pair->committed(fn (): string => app(PreviewPrescription::class)->handle($this->doctor, $this->consult->id, $version)->wordsHash);
        $this->prescription = $this->pair->on(fn (): string => Prescription::query()->where('consult_id', $this->consult->id)->where('status', '<>', 'cancelled')->sole()->id);

        return $version;
    };
    $this->sign = function (): string {
        ($this->as)($this->doctor, $this->device);
        $signed = app(SignPrescription::class)->handle($this->doctor, $this->prescription, $this->hash);

        return $signed->wasThere ? 'already' : 'signed';
    };
    $this->state = fn (): ?string => $this->pair->on(fn (): ?string => Prescription::query()->whereKey($this->prescription)->value('status'));
    $this->consultNow = fn (): Consult => $this->pair->on(fn (): Consult => $this->consult->refresh());
});

afterEach(function (): void {
    $this->pair->down();
});

function rx_race_version(SavedDraft $saved): string
{
    return (string) ETag::of('prescription_versions', $saved->version->id);
}

it('R1: makes one signature of two taps, and both hear "signed"', function (string $level): void {
    ($this->ready)();
    $answer = $this->pair->raceThenAgain($level, $this->sign, $this->sign);

    expect($answer)->toBe(['waited' => true, 'value' => 'already', 'error' => null])
        ->and($this->pair->on(fn (): int => DB::table('audit_logs')->where('action', 'prescription.signed')
            ->whereIn('subject_id', PrescriptionVersion::query()->where('prescription_id', $this->prescription)->select('id'))->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('R2: signs nothing the doctor has not seen when another window saves a moment before', function (string $level): void {
    $version = ($this->ready)();
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->save)($version, 'Typhoid'), $this->sign);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'changed_since_preview'])->and(($this->state)())->toBe('draft');
})->with(RacePair::LEVELS);

it('R2: refuses the other window when the signature came first', function (string $level): void {
    $version = ($this->ready)();
    $answer = $this->pair->raceThenAgain($level, $this->sign, fn (): string => ($this->save)($version, 'Typhoid')->version->id);

    expect($answer['waited'])->toBeTrue()->and($answer['value'])->toBeNull()->and($answer['error'])->not->toBeNull()
        ->and(($this->state)())->toBe('signed')
        ->and($this->pair->on(fn (): ?string => PrescriptionVersion::query()->where('prescription_id', $this->prescription)->sole()->diagnosis_enc))->toBe('Fever');
})->with(RacePair::LEVELS);

it('R3: asks the new rules, or the signature came first', function (string $level, bool $rulesFirst): void {
    ($this->ready)();
    $newRules = fn (): string => RxFixtures::rules([]);
    $answer = $rulesFirst ? $this->pair->raceThenAgain($level, $newRules, $this->sign) : $this->pair->raceThenAgain($level, $this->sign, $newRules);

    expect($answer['waited'])->toBeTrue()->and(($this->state)())->toBe($rulesFirst ? 'draft' : 'signed');
    if ($rulesFirst) {
        expect($answer['value'])->toBeNull();
    } else {
        expect($answer['error'])->toBeNull();
    }
})->with(RacePair::LEVELS)->with(['the rules first' => true, 'the signature first' => false]);

it('R4: never signs a content that becomes forbidden, and the forbidding always arrives', function (string $level, bool $forbidFirst): void {
    ($this->ready)();
    $id = $this->pair->on(fn (): string => IngredientFactory::named('paracetamol')[0]);
    $forbid = function () use ($id): array {
        ($this->as)($this->office);

        return app(ForbidContent::class)->handle($this->office, $id, 'A letter of the test', 'The law has changed');
    };
    $answer = $forbidFirst ? $this->pair->raceThenAgain($level, $forbid, $this->sign) : $this->pair->raceThenAgain($level, $this->sign, $forbid);

    expect($answer['waited'])->toBeTrue()
        ->and($this->pair->on(fn (): bool => (bool) DB::table('ingredients')->where('id', $id)->value('never_remote')))->toBeTrue()
        ->and(($this->state)())->toBe($forbidFirst ? 'draft' : 'signed');
    if ($forbidFirst) {
        expect($answer['value'])->toBeNull();
    } else {
        expect($answer)->toMatchArray(['value' => ['paracetamol'], 'error' => null]);
    }
})->with(RacePair::LEVELS)->with(['the forbidding first' => true, 'the signature first' => false]);

it('R5: makes one prescription of a first save in two windows', function (string $level): void {
    $save = fn (): string => ($this->save)()->prescription->id;
    $answer = $this->pair->raceThenAgain($level, $save, $save);

    expect($answer['waited'])->toBeTrue()
        ->and($this->pair->on(fn (): int => Prescription::query()->where('consult_id', $this->consult->id)->count()))->toBe(1)
        ->and($this->pair->on(fn (): int => PrescriptionVersion::query()->whereIn('prescription_id', Prescription::query()->where('consult_id', $this->consult->id)->select('id'))->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('R5: makes one new prescription after a cancel in two windows', function (string $level): void {
    ($this->ready)();
    $this->pair->committed($this->sign);
    $this->pair->committed(fn () => app(CancelPrescription::class)->byDoctor($this->doctor, $this->prescription, 'It was for somebody else'));
    $this->clock->advance('1 second');
    $save = fn (): string => ($this->save)()->prescription->id;
    $answer = $this->pair->raceThenAgain($level, $save, $save);

    expect($answer['waited'])->toBeTrue()
        ->and($this->pair->on(fn (): int => Prescription::query()->where('consult_id', $this->consult->id)->where('status', 'draft')->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('R6: never signs a change of a prescription that is cancelled in the same instant', function (string $level, bool $cancelFirst): void {
    ($this->ready)();
    $this->pair->committed($this->sign);
    $this->clock->advance('1 second');
    $version = $this->pair->committed(function (): string {
        $change = app(StartChange::class)->handle($this->doctor, $this->prescription, 'The dose was too high');

        return (string) ETag::of('prescription_versions', $change->id);
    });
    $this->hash = $this->pair->committed(fn (): string => app(PreviewPrescription::class)->handle($this->doctor, $this->consult->id, $version)->wordsHash);
    $cancel = function (): string {
        ($this->as)($this->doctor, $this->device);

        return app(CancelPrescription::class)->byDoctor($this->doctor, $this->prescription, 'She must not take it')->status;
    };
    $answer = $cancelFirst ? $this->pair->raceThenAgain($level, $cancel, $this->sign) : $this->pair->raceThenAgain($level, $this->sign, $cancel);

    // Whoever comes second: at the end it is cancelled, and no version of it is valid.
    expect($answer['waited'])->toBeTrue()->and(($this->state)())->toBe('cancelled')
        ->and($this->pair->on(fn (): int => PrescriptionVersion::query()->where('prescription_id', $this->prescription)->where('status', 'signed')->count()))->toBe(0);
    if ($cancelFirst) {
        expect($answer['value'])->toBeNull();
    } else {
        expect($answer['error'])->toBeNull();
    }
})->with(RacePair::LEVELS)->with(['the cancel first' => true, 'the signature first' => false]);

it('R7 and R13: ends a consult once, whoever else ends it', function (string $level, string $who, bool $endFirst): void {
    ($this->ready)();
    $end = function () use ($who): string {
        if ($who === 'the doctor') {
            ($this->as)($this->doctor, $this->device);

            return (string) app(CloseConsult::class)->handle($this->doctor, $this->consult->id, 'no_prescription', 'The talk was enough for her')->closeKind;
        }
        ($this->as)($this->office);

        return (string) app(CloseForDoctor::class)->handle($this->office, $this->consult->id, 'The doctor is in hospital')->closeKind;
    };
    $answer = $endFirst ? $this->pair->raceThenAgain($level, $end, $this->sign) : $this->pair->raceThenAgain($level, $this->sign, $end);
    $consult = ($this->consultNow)();

    expect($answer['waited'])->toBeTrue()->and($answer['value'])->toBeNull()->and($answer['error'])->not->toBeNull()
        ->and($consult->status)->toBe('closed')
        ->and($consult->close_kind)->toBe($endFirst ? ($who === 'the doctor' ? 'no_prescription' : 'unable_to_complete') : 'signed')
        ->and(($this->state)())->toBe($endFirst ? null : 'signed');
})->with(RacePair::LEVELS)->with(['the doctor', 'the office'])->with(['the end first' => true, 'the signature first' => false]);

it('R14: owes the part of a call that was not enough once, when the end of the call and the closing for the doctor meet', function (string $level, bool $callFirst): void {
    $bookingId = $this->consult->booking_id;
    $this->pair->committed(fn (): int => Booking::query()->whereKey($bookingId)->update(['status' => 'completed', 'pay_by' => null]));
    // As the end of the call does it: the booking first, then the consult ("Lock order"), with another part so that the two can be told apart.
    $call = fn (): bool => DB::transaction(function () use ($bookingId): bool {
        Booking::query()->whereKey($bookingId)->lockForUpdate()->sole();
        Consult::query()->whereKey($this->consult->id)->lockForUpdate()->sole()->update(['service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound']);

        return app(RefundDoor::class)->owe($bookingId, 5000, 'call_not_enough');
    });
    $close = function (): bool {
        ($this->as)($this->office);

        return app(CloseForDoctor::class)->handle($this->office, $this->consult->id, 'The doctor is in hospital')->closedForDoctor;
    };
    $answer = $callFirst ? $this->pair->raceThenAgain($level, $call, $close) : $this->pair->raceThenAgain($level, $close, $call);
    $consult = ($this->consultNow)();

    // The second one waits for the booking, does its own part and owes nothing more.
    expect($answer)->toBe(['waited' => true, 'value' => $callFirst, 'error' => null])
        ->and($this->pair->on(fn (): ?int => Booking::query()->findOrFail($bookingId)->refund_bp))->toBe($callFirst ? 5000 : 10000)
        ->and($this->pair->on(fn (): int => DB::table('audit_logs')->where('action', 'booking.refund_owed')->where('subject_id', $bookingId)->count()))->toBe(1)
        ->and($consult->only(['status', 'closed_for_doctor', 'service_outcome']))->toBe(['status' => 'closed', 'closed_for_doctor' => true, 'service_outcome' => 'not_enough']);
})->with(RacePair::LEVELS)->with(['the call first' => true, 'the closing first' => false]);

// No transaction is open while a paper is made, so there is no older picture of the database to look at: one level is all there is.
it('R8: keeps one file when two workers make the same paper', function (): void {
    ($this->ready)();
    $versionId = $this->pair->committed(function (): string {
        ($this->sign)();

        return (string) Prescription::query()->whereKey($this->prescription)->value('current_version_id');
    });
    Papers::maker();
    $make = static fn (): bool => app(MakePaper::class)->handle($versionId);
    try {
        $answer = $this->pair->race('READ COMMITTED', $make, $make);
        [$fileId, $files] = $this->pair->on(static fn (): array => [PrescriptionVersion::query()->whereKey($versionId)->value('pdf_file_id'), StoredFile::query()->where('object_key', 'like', 'prescriptions/%')->orderBy('id')->get()]);
        $kept = $files->whereNull('deleted_at');

        // The second one had made a paper of its own, and took it away again.
        expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])->and($files)->toHaveCount(2)
            ->and($kept->pluck('id')->all())->toBe([$fileId])
            ->and($files->map(static fn (StoredFile $file): bool => Papers::bucket()->exists($file->object_key))->all())->toBe($files->map(static fn (StoredFile $file): bool => $file->id === $fileId)->all());
    } finally {
        $this->pair->on(static fn () => Papers::cleanBucket());
    }
});

it('R11: signs nothing with a login that is signed out everywhere in the same instant', function (string $level, bool $outFirst): void {
    ($this->ready)();
    $out = fn (): int => count(app(SignOutOtherDevices::class)->handle($this->doctor, null));
    $answer = $outFirst ? $this->pair->raceThenAgain($level, $out, $this->sign) : $this->pair->raceThenAgain($level, $this->sign, $out);

    expect($answer['waited'])->toBeTrue()->and(($this->state)())->toBe($outFirst ? 'draft' : 'signed');
    if ($outFirst) {
        // Our own question says no, so the doctor reads "sign in again" and not the error of the database behind it.
        expect($answer['value'])->toBeNull()->and((string) $answer['error'])->toStartWith(AuthenticationException::class);
    } else {
        expect($answer)->toMatchArray(['value' => 1, 'error' => null]);
    }
})->with(RacePair::LEVELS)->with(['signed out first' => true, 'the signature first' => false]);

it('R11: the database refuses it by itself when nobody asked the login before', function (string $level): void {
    ($this->ready)();
    // An Action that forgot to ask. Only the guard of the database stands between.
    app()->instance(StillSignedIn::class, new class implements StillSignedIn
    {
        public function assert(string $userId): void {}
    });
    $answer = $this->pair->raceThenAgain($level, fn (): int => count(app(SignOutOtherDevices::class)->handle($this->doctor, null)), $this->sign);

    expect($answer['value'])->toBeNull()->and($answer['error'])->not->toBeNull()->and(($this->state)())->toBe('draft');
})->with(RacePair::LEVELS);

it('R12: signs nothing for a doctor whose approval ends in the same instant', function (string $level, bool $endFirst): void {
    ($this->ready)();
    $end = fn (): int => DB::table('doctors')->where('id', $this->consult->doctor_id)->update(['status' => 'suspended', 'is_bookable' => false]);
    $answer = $endFirst ? $this->pair->raceThenAgain($level, $end, $this->sign) : $this->pair->raceThenAgain($level, $this->sign, $end);

    expect($answer['waited'])->toBeTrue()->and(($this->state)())->toBe($endFirst ? 'draft' : 'signed');
    if ($endFirst) {
        expect($answer['value'])->toBeNull();
    } else {
        expect($answer)->toMatchArray(['value' => 1, 'error' => null]);
    }
})->with(RacePair::LEVELS)->with(['the end first' => true, 'the signature first' => false]);

it('R15: says that it was the own side when a medical lead comes to care for the patient in the same instant', function (string $level): void {
    ($this->ready)();
    $this->pair->committed($this->sign);
    $care = function (): void {
        app(RxLocks::class)->person($this->consult->person_id);
        PayFixtures::samePhone($this->office, BookingFixtures::caregiver(Person::query()->findOrFail($this->consult->person_id), ['bookings'], text: null));
    };
    $answer = $this->pair->raceThenAgain($level, $care, function (): string {
        ($this->as)($this->office);

        return app(CancelPrescription::class)->byOffice($this->office, $this->prescription, 'The doctor has left us')->status;
    });

    $line = $this->pair->on(fn (): mixed => DB::table('audit_logs')->where('action', 'prescription.cancelled')
        ->whereIn('subject_id', PrescriptionVersion::query()->where('prescription_id', $this->prescription)->select('id'))->sole()->after);

    expect($answer)->toBe(['waited' => true, 'value' => 'cancelled', 'error' => null])->and(json_decode((string) $line, true)['own_side'] ?? null)->toBeTrue();
})->with(RacePair::LEVELS);
