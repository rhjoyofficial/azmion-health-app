<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Prescriptions\Checks\RunningLine;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\MedicineInteraction;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Reads\NotOpenedYet;
use App\Modules\Prescriptions\Support\MedicineTimes;
use App\Modules\Prescriptions\Support\RunningMedicines;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActingFor;
use Tests\Support\PagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;

/*
 * A new medicine that does not go together with one the patient keeps private (plan-WP-17 decision 17). The doctor learns nothing; whoever may
 * see both medicines is told at once; the bell waits until somebody of them has read it.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol', 'loratadine', 'warfarin']);
    array_map(IngredientFactory::named(...), ['paracetamol', 'loratadine', 'warfarin']);
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->caregiver = ActingFor::asCaregiver($this->person, ['prescriptions']);
    $this->sign = function (string $content, ?Person $person = null): Prescription {
        [$this->consult, $this->doctor] = RxFixtures::writing(person: $person ?? $this->person);

        return RxFixtures::signed($this->consult, $content);
    };
    /** A private paper, then a new one by another doctor with the same content: serious, always. */
    $this->clash = function (): Prescription {
        $this->hidden = ($this->sign)('paracetamol');
        RxFixtures::hide($this->hidden);

        return ($this->sign)('paracetamol');
    };
    $this->page = function (User $who, Prescription $paper): array {
        PeopleFixtures::web($who);

        return PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1];
    };
    $this->answer = function (User $who, string $what): int {
        PeopleFixtures::web($who);

        return RxFixtures::post('/app/private-conflicts/'.PrescriptionPrivateConflict::query()->sole()->id."/{$what}", [])->status();
    };
    $this->told = fn (User $who, string $key): int => Notification::query()->where('user_id', $who->id)->where('template_key', $key)->count();
});

it('tells the person and not the caregiver who may not see it, on the page, in the app and by SMS', function (): void {
    $paper = ($this->clash)();
    $mine = ($this->page)($this->user, $paper);
    $theirs = ($this->page)($this->caregiver, $paper);

    $contract = new PagesContract(['types/prescriptions-patient.d.ts']);
    expect([...$contract->mismatches('RxPrivateNote', $mine['notes'][0]), ...$contract->mismatches('RxBell', $mine['reminders'][0])])->toBe([]);

    expect($mine['notes'])->toHaveCount(1)->and($mine['notes'][0])->toMatchArray(['isSerious' => true, 'isRead' => false, 'isShown' => false])
        ->and(array_column($mine['reminders'], 'waits'))->toBe([true])
        ->and($theirs['notes'])->toBe([])
        // The one line that reaches everybody, because it is always there.
        ->and([$mine['person'], $theirs['person']])->toBe(array_fill(0, 2, ['name' => $this->person->display_name, 'hasLogin' => true]))
        // Who has the own login open does not read that they should open it there; that hangs on who reads and never on a note.
        ->and([$mine['isOwn'], $theirs['isOwn']])->toBe([true, false])
        ->and([($this->told)($this->user, 'prescription.note'), ($this->told)($this->caregiver, 'prescription.note')])->toBe([1, 0])
        ->and(MessageLog::query()->where('channel', 'sms')->where('circle', 'side_hidden_item')->pluck('user_id')->all())->toBe([$this->user->id]);
});

it('warns the patient of a medicine from a hidden consult, and the doctor learns nothing of it', function (): void {
    $other = ($this->sign)('paracetamol');
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => $other->consult_id, 'hidden_from_user_id' => null]);
    $paper = ($this->sign)('paracetamol');

    $note = PrescriptionPrivateConflict::query()->sole();
    expect($note->serious)->toBeTrue()->and(DB::table('prescription_items')->where('id', $note->hidden_item_id)->value('version_id'))->toBe($other->current_version_id)
        ->and(($this->page)($this->user, $paper)['notes'])->toHaveCount(1)->and(($this->told)($this->user, 'prescription.note'))->toBe(1);
    // What the doctor gets back for the same lines names no other prescription.
    $found = RxFixtures::check(PrescriptionVersion::query()->findOrFail($paper->current_version_id));
    expect($found->toAnswer())->toBe([])->and((string) json_encode($found))->not->toContain($other->number);
});

it('is a quiet line for a quiet pair: no SMS, no list of the office, and nothing waits', function (): void {
    MedicineInteraction::factory()->create(['generic_a' => 'paracetamol', 'generic_b' => 'warfarin', 'severity' => 'moderate']);
    RxFixtures::hide(($this->sign)('warfarin'));
    $paper = ($this->sign)('paracetamol');
    $page = ($this->page)($this->user, $paper);

    expect(array_column($page['notes'], 'isSerious'))->toBe([false])->and(array_column($page['reminders'], 'waits'))->toBe([false])
        ->and([($this->told)($this->user, 'prescription.quiet_note'), ($this->told)($this->user, 'prescription.note')])->toBe([1, 0])
        ->and(MessageLog::query()->where('channel', 'sms')->where('circle', 'side_hidden_item')->count())->toBe(0)
        ->and(app(NotOpenedYet::class)->page()->total())->toBe(0);
});

it('lets the bell ring only after somebody who may see it has read it', function (): void {
    $paper = ($this->clash)();
    $bell = MedicationReminder::query()->whereIn('prescription_item_id', DB::table('prescription_items')->select('id')->where('version_id', $paper->current_version_id))->sole();
    $this->clock->advance('1 day');
    $rings = fn (): bool => app(MedicineTimes::class)->stillWanted($bell->id, $this->user->id);
    expect($rings())->toBeFalse();

    expect(($this->answer)($this->caregiver, 'read'))->toBe(404)->and(($this->answer)(PeopleFixtures::patient('Kamal Hossain')[0], 'read'))->toBe(404)->and($rings())->toBeFalse();
    expect(($this->answer)($this->user, 'read'))->toBe(204)->and($rings())->toBeTrue();
    $row = PrescriptionPrivateConflict::query()->sole();
    expect($row->read_by)->toBe($this->user->id);
    // Read again: the first time stands.
    $this->clock->advance('1 minute');
    expect(($this->answer)($this->user, 'read'))->toBe(204)->and(PrescriptionPrivateConflict::query()->sole()->read_at)->toEqual($row->read_at);
});

it('shows the one medicine to this doctor, who from then on is warned, and to no other', function (): void {
    $paper = ($this->clash)();
    [$consult, $doctor] = [$this->consult, $this->doctor];
    $another = RxFixtures::doctorOf(RxFixtures::ended());
    $seen = fn (User $who): array => array_map(static fn (RunningLine $one): array => [$one->name, $one->number],
        app(RunningMedicines::class)->visibleTo($who->id, $this->person->id, $paper->id, $this->clock->now()->toDateString()));
    $names = DB::table('prescription_items')->where('version_id', $this->hidden->current_version_id)->pluck('name_snapshot')->all();
    expect($seen($doctor))->toBe([]);

    expect(($this->answer)($this->caregiver, 'show'))->toBe(404)->and(($this->answer)($this->user, 'show'))->toBe(204)->and(($this->answer)($this->user, 'show'))->toBe(204);

    expect($seen($doctor))->toBe([[$names[0], '']])->and($seen($another))->toBe([])
        ->and(app(RunningMedicines::class)->hiddenFrom($doctor->id, $this->person->id, $paper->id, $this->clock->now()->toDateString()))->toBe([])
        ->and(($this->told)($doctor, 'prescription.shown_to_doctor'))->toBe(1)
        ->and(Notification::query()->where('template_key', 'prescription.shown_to_doctor')->sole()->data)->toMatchArray(['type' => 'consult_prescription', 'id' => $consult->id])
        ->and(DB::table('audit_logs')->where('action', 'prescription.hidden_medicine_shown')->count())->toBe(1)
        ->and(PrescriptionPrivateConflict::query()->sole()->read_at)->not->toBeNull();

    // Any change is checked like every other from now on.
    RxFixtures::freshLogin($doctor);
    RxFixtures::post("/console/prescriptions/{$paper->id}/change", ['reason' => 'She told me about it'])->assertCreated();
    $draft = (string) DB::table('prescription_versions')->where('prescription_id', $paper->id)->where('status', 'draft')->value('id');
    $found = RxFixtures::check(PrescriptionVersion::query()->findOrFail($draft))->toAnswer();
    expect($found)->toHaveCount(1)->and($found[0]->textEn)->toContain('The patient told you about it')->not->toContain($this->hidden->number);
});

it('answers nothing any more for a paper that was cancelled', function (): void {
    $paper = ($this->clash)();
    RxFixtures::freshLogin($this->doctor);
    RxFixtures::post("/console/prescriptions/{$paper->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();

    expect(($this->answer)($this->user, 'show'))->toBe(409)->and(($this->page)($this->user, $paper)['notes'])->toBe([])
        ->and(PrescriptionPrivateConflict::query()->sole()->shown_to_doctor_at)->toBeNull();
});
