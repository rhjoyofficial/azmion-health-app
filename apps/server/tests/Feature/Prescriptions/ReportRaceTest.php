<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Prescriptions\Actions\AnswerReport;
use App\Modules\Prescriptions\Actions\CancelPrescription;
use App\Modules\Prescriptions\Actions\Drafts\PreviewPrescription;
use App\Modules\Prescriptions\Actions\Drafts\SaveDraft;
use App\Modules\Prescriptions\Actions\Patient\SendReport;
use App\Modules\Prescriptions\Actions\SignPrescription;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Support\MedicineTimes;
use Database\Factories\Prescriptions\IngredientFactory;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalendarFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RacePair;
use Tests\Support\RxFixtures;
use Tests\Support\VaultFixtures;

/*
 * The races of what comes after the signature (plan-WP-17, "Races", R9 and R10): two connections that commit, ordered by what the database
 * says and never by a pause.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->pair = new RacePair;
    $this->clock = TestClock::install(RxFixtures::databaseNow());
    [$this->patient, $this->person, $this->doctor, $this->consult, $this->papers] = $this->pair->committed(function (): array {
        (new NotificationTemplateSeeder)->run();
        RxFixtures::rules(['paracetamol']);
        IngredientFactory::named('paracetamol');
        [$patient, $person] = PeopleFixtures::patient();
        $doctorId = CalendarFixtures::doctor();
        $booking = Booking::factory()->create(['slot_id' => Slot::factory()->create(['doctor_id' => $doctorId])->id, 'person_id' => $person->id]);
        $consult = Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]);
        $consult->update(['status' => 'ended', 'ended_at' => app(Clock::class)->now(), 'service_outcome' => 'enough']);
        RxFixtures::ticked($consult);

        return [$patient, $person, User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id')), $consult->refresh(),
            [VaultFixtures::item($person)->id, VaultFixtures::item($person)->id]];
    });
    $this->clock->advance('1 second');
    $this->pair->committed(function (): void {
        $this->devices = [];
        foreach ([$this->patient, $this->doctor] as $user) {
            $this->devices[$user->id] = (string) DeviceSession::factory()->create(['user_id' => $user->id])->getKey();
        }
    });
    $this->as = function (User $user): void {
        auth()->setUser($user);
        app(AuditContext::class)->setDeviceSessionId($this->devices[$user->id]);
    };
    $this->prescription = $this->pair->committed(function (): string {
        ($this->as)($this->doctor);
        $draft = RxFixtures::draftInput([RxFixtures::lineInput()], null);
        unset($draft['version']);
        $saved = app(SaveDraft::class)->handle($this->doctor, $this->consult->id, $draft, null);
        $id = Prescription::query()->where('consult_id', $this->consult->id)->sole()->id;
        $hash = app(PreviewPrescription::class)->handle($this->doctor, $this->consult->id, (string) ETag::of('prescription_versions', $saved->version->id))->wordsHash;
        app(SignPrescription::class)->handle($this->doctor, $id, $hash);

        return $id;
    });
    $this->send = fn (int $which): Closure => function () use ($which): string {
        ($this->as)($this->patient);

        return app(SendReport::class)->handle($this->patient, $this->consult->id, [$this->papers[$which]], null)->id;
    };
});

afterEach(function (): void {
    $this->pair->down();
});

it('R10: makes one report of two that are sent for one consult at once, with the papers of both', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, ($this->send)(0), ($this->send)(1));
    [$chats, $papers] = $this->pair->on(static fn (): array => [DoctorChat::query()->pluck('id')->all(), DoctorChatMessage::query()->whereNotNull('file_id')->count()]);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and($chats)->toBe([$answer['value']])->and($papers)->toBe(2);
})->with(RacePair::LEVELS);

it('R10: never adds a paper behind an answer that comes in the same instant', function (string $level, bool $answerFirst): void {
    $chatId = $this->pair->committed(($this->send)(0));
    $reply = function () use ($chatId): bool {
        ($this->as)($this->doctor);

        return app(AnswerReport::class)->handle($this->doctor, $chatId, 'Go on as before', false)->answeredAt !== null;
    };
    $answer = $answerFirst ? $this->pair->raceThenAgain($level, $reply, ($this->send)(1)) : $this->pair->raceThenAgain($level, ($this->send)(1), $reply);
    $papers = $this->pair->on(static fn (): int => DoctorChatMessage::query()->whereNotNull('file_id')->count());

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($answerFirst ? 'report_answered' : null)->and($papers)->toBe($answerFirst ? 1 : 2);
})->with(RacePair::LEVELS)->with(['the answer first' => true, 'the paper first' => false]);

it('R9: rings before a cancel or not at all', function (): void {
    [$bell, $userId] = $this->pair->on(fn (): array => [MedicationReminder::query()->orderBy('id')->firstOrFail()->id, $this->patient->id]);
    $this->clock->advance('1 day');
    $rings = static fn (): bool => app(MedicineTimes::class)->stillWanted($bell, $userId);
    $cancel = function (): string {
        ($this->as)($this->doctor);

        return app(CancelPrescription::class)->byDoctor($this->doctor, $this->prescription, 'She must not take it')->status;
    };
    expect($this->pair->on($rings))->toBeTrue();
    // While the cancel is not finished the bell does not wait for it: it rings before the cancel.
    $answer = $this->pair->race('READ COMMITTED', $cancel, $rings);

    expect($answer)->toBe(['waited' => false, 'value' => true, 'error' => null])->and($this->pair->on($rings))->toBeFalse();
});
