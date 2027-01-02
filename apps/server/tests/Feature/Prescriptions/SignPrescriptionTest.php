<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Calls\Models\ConsultChecklistItem;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Prescriptions\Events\PrescriptionReplaced;
use App\Modules\Prescriptions\Events\PrescriptionSigned;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\WordsSeal;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\MessageFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\SmallAccount;

/*
 * The signature (plan-WP-17 decisions 20 to 25): what is signed is what the preview showed, one tap or ten give one signature, and
 * whoever may not sign is refused before anything is written.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol', 'amoxicillin', 'warfarin', 'aspirin']);
    IngredientFactory::named('paracetamol, amoxicillin, warfarin, aspirin');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->saved = RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();
    $this->id = $this->saved->json('prescriptionId');
    $this->sign = fn (array $data, ?string $key = null) => RxFixtures::post("/console/prescriptions/{$this->id}/sign", $data, $key);
    $this->hash = fn (): string => RxFixtures::hash($this->consult, $this->saved->json('version'));
});

it('signs what the preview showed, seals it and closes the consult', function (): void {
    Event::fake([PrescriptionSigned::class]);
    ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk()->assertJsonPath('wasSignedBefore', false);

    $version = PrescriptionVersion::query()->sole();
    $words = (new PrescriptionWords)->readPatient((string) $version->patient_words_enc);
    expect($version->status)->toBe('signed')
        ->and($words->number)->toBe($this->saved->json('number'))
        ->and($words->diagnosis)->toBe('Fever')
        ->and($words->lines[0]->name)->toBe($this->saved->json('lines.0.name'))
        ->and(app(WordsSeal::class)->holds($version))->toBeTrue()
        ->and($version->check_number_enc)->toMatch('/\A\d{6}\z/')
        ->and(Prescription::query()->sole()->only(['status', 'current_version_id']))->toBe(['status' => 'signed', 'current_version_id' => $version->id])
        ->and($this->consult->refresh()->only(['status', 'close_kind', 'closed_by', 'close_reason_enc']))
        ->toBe(['status' => 'closed', 'close_kind' => 'signed', 'closed_by' => $this->doctor->id, 'close_reason_enc' => null])
        ->and($this->consult->checklist_done_at)->not->toBeNull()
        ->and($this->consult->followup_window_until)->not->toBeNull();
    Event::assertDispatchedTimes(PrescriptionSigned::class, 1);
});

it('keeps the facts, the answers and the warnings out of the words of the patient', function (): void {
    ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk();
    $version = PrescriptionVersion::query()->sole();

    expect($version->patient_words_enc)->not->toContain('pregnan', 'allerg')
        ->and($version->record_words_enc)->toContain('pregnancy', 'allergies')
        ->and(DB::table('prescription_versions')->value('patient_words_enc'))->not->toContain('Fever');
});

it('breaks the seal when one letter of the words changes behind our back', function (): void {
    ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk();
    $version = PrescriptionVersion::query()->sole();

    foreach (['patient_words_enc', 'record_words_enc'] as $part) {
        $changed = clone $version;
        $changed->{$part} = str_replace('1', '2', (string) $version->{$part});
        expect(app(WordsSeal::class)->holds($changed))->toBeFalse();
    }
    // The words are whole and only the hash beside them says something else: the lists of the night copy that hash.
    foreach (['content_hash', 'record_hash'] as $hash) {
        $changed = clone $version;
        $changed->{$hash} = str_repeat('a', 32);
        expect(app(WordsSeal::class)->holds($changed))->toBeFalse();
    }
    $other = clone $version;
    $other->id = (string) Str::uuid7();
    expect(app(WordsSeal::class)->holds($other))->toBeFalse();
});

it('gives one signature for two taps, with one key and with two', function (): void {
    $hash = ($this->hash)();
    $key = (string) Str::uuid();
    $first = ($this->sign)(['wordsHash' => $hash], $key)->assertOk();
    ($this->sign)(['wordsHash' => $hash], $key)->assertOk()->assertJsonPath('signedAt', $first->json('signedAt'));
    ($this->sign)(['wordsHash' => $hash])->assertOk()->assertJsonPath('signedAt', $first->json('signedAt'))->assertJsonPath('wasSignedBefore', true);
    ($this->sign)(['wordsHash' => str_repeat('0', 64)])->assertStatus(409)->assertJsonPath('code', 'nothing_to_sign');

    expect(DB::table('audit_logs')->where('action', 'prescription.signed')->count())->toBe(1);
});

it('shows every content of a line with its name and its strength, as the page reads it (RxWordsLine)', function (): void {
    $contents = $this->postJson("/console/consults/{$this->consult->id}/prescription/preview", ['version' => $this->saved->json('version')])
        ->assertOk()->json('words.lines.0.contents');

    expect($contents)->toHaveCount(1)
        ->and(array_keys($contents[0]))->toBe(['name', 'strength'])
        ->and($contents[0]['name'])->toBe('paracetamol');
});

it('refuses words that changed after the preview', function (): void {
    $hash = ($this->hash)();
    RxFixtures::save($this->consult, $this->saved->json('lines'), $this->saved->json('version'), ['diagnosis' => 'Something else'])->assertOk();

    ($this->sign)(['wordsHash' => $hash])->assertStatus(409)->assertJsonPath('code', 'changed_since_preview');
    expect(PrescriptionVersion::query()->sole()->status)->toBe('draft')
        ->and($this->consult->refresh()->status)->toBe('ended');
});

it('refuses what is not complete', function (array $over, string $code): void {
    $lines = $over['lines'] ?? $this->saved->json('lines');
    $this->saved = RxFixtures::save($this->consult, $lines, $this->saved->json('version'), $over)->assertOk();

    ($this->sign)(['wordsHash' => ($this->hash)()])->assertStatus(409)->assertJsonPath('code', $code);
})->with([
    'no diagnosis' => [['diagnosis' => ' '], 'diagnosis_missing'],
    'allergies not asked' => [['facts' => ['allergies' => ['answer' => null], 'pregnancy' => 'no', 'age_years' => 40]], 'facts_missing'],
    'nothing at all' => [['lines' => []], 'nothing_written'],
]);

it('refuses a content that is never written by telemedicine, and one that became it after the preview', function (): void {
    $hash = ($this->hash)();
    DB::table('ingredients')->where('name', 'paracetamol')->update(['never_remote' => true, 'never_remote_source' => 'A new gazette']);

    ($this->sign)(['wordsHash' => $hash])->assertStatus(409)->assertJsonPath('code', 'stopped');
    expect(PrescriptionVersion::query()->sole()->status)->toBe('draft');
});

it('waits for the answer to a serious warning and puts the reason into the record', function (): void {
    PersonAllergy::factory()->create(['person_id' => $this->consult->person_id, 'substance' => 'paracetamol', 'substance_generic' => null]);
    ($this->sign)(['wordsHash' => ($this->hash)()])->assertStatus(409)->assertJsonPath('code', 'answers_missing');

    $page = $this->getJson("/console/consults/{$this->consult->id}/prescription");
    $key = collect($page->json('draft.check.findings'))->firstWhere('level', 'serious')['key'];
    $this->saved = RxFixtures::save($this->consult, $this->saved->json('lines'), $this->saved->json('version'), ['answers' => [['key' => $key, 'text' => 'It was a rash from soap']]])->assertOk();
    ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk();

    $version = PrescriptionVersion::query()->sole();
    expect($version->record_words_enc)->toContain('It was a rash from soap')
        ->and($version->patient_words_enc)->not->toContain('soap');
});

it('refuses who may not sign', function (Closure $change, string $code, int $status): void {
    $hash = ($this->hash)();
    $change($this);

    ($this->sign)(['wordsHash' => $hash])->assertStatus($status)->assertJsonPath('code', $code);
    expect(PrescriptionVersion::query()->sole()->status)->toBe('draft');
})->with([
    'papers ran out' => [fn (object $test) => Doctor::query()->whereKey($test->consult->doctor_id)->update(['credentials_valid_until' => $test->clock->now()->subDays(2)->toDateString()]), 'may_not_practise', 409],
    'signed in 13 hours ago' => [fn (object $test) => DB::table('device_sessions')->where('user_id', $test->doctor->id)->update(['created_at' => $test->clock->now()->subHours(13)]), 'second_step_needed', 403],
]);

it('signs with an old login once the second step is fresh', function (): void {
    DB::table('device_sessions')->where('user_id', $this->doctor->id)->update(['created_at' => $this->clock->now()->subHours(13), 'step_up_at' => $this->clock->now()]);

    ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk();
});

it('is locked on a real website until everything is there', function (): void {
    $hash = ($this->hash)();
    MessageFixtures::setting('system.sample_mode', false);
    MessageFixtures::setting('rx.signing_enabled', true);

    $refused = ($this->sign)(['wordsHash' => $hash])->assertStatus(409)->assertJsonPath('code', 'signing_locked');
    expect($refused->json('missing'))->toContain('sample_medicines', 'rules_not_real')->not->toContain('switched_off')->not->toContain('patient_side_missing');
});

it('does not sign while the call runs', function (): void {
    DB::table('consults')->where('id', $this->consult->id)->update(['status' => 'ended']);
    $running = $this->consult;
    SmallAccount::aside(function () use ($running): void {
        DB::statement('ALTER TABLE consults DISABLE TRIGGER consults_guard');
        DB::table('consults')->where('id', $running->id)->update(['status' => 'in_progress', 'ended_at' => null]);
        DB::statement('ALTER TABLE consults ENABLE TRIGGER consults_guard');
    });

    ($this->sign)(['wordsHash' => ($this->hash)()])->assertStatus(409)->assertJsonPath('code', 'call_running');
});

it('asks for a reason when a point of the checklist is open, and writes no time that is not true', function (): void {
    ConsultChecklistItem::query()->where('item_key', 'said_name_degree')->delete();
    $hash = ($this->hash)();

    ($this->sign)(['wordsHash' => $hash])->assertStatus(422)->assertJsonPath('code', 'reason_missing')->assertJsonPath('openPoints', ['said_name_degree']);
    expect(PrescriptionVersion::query()->sole()->status)->toBe('draft');

    ($this->sign)(['wordsHash' => $hash, 'closeReason' => 'The patient knows me for years'])->assertOk();
    expect($this->consult->refresh()->only(['checklist_done_at', 'close_reason_enc']))->toBe(['checklist_done_at' => null, 'close_reason_enc' => 'The patient knows me for years']);
});

it('is not there for another doctor', function (): void {
    $hash = ($this->hash)();
    RxFixtures::writing();

    ($this->sign)(['wordsHash' => $hash])->assertNotFound();
});

it('tells only the patient of a clash with a medicine that is hidden from this doctor', function (): void {
    $hidden = RxFixtures::signedFor($this->consult->person_id, 'paracetamol');
    RxFixtures::hide($hidden);

    $page = $this->getJson("/console/consults/{$this->consult->id}/prescription")->assertOk();
    expect($page->json('draft.check.findings'))->toBe($this->saved->json('check.findings'))
        ->and($page->json('patient.running'))->toBe([]);
    $answer = ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk();

    $version = PrescriptionVersion::query()->where('prescription_id', $this->id)->sole();
    expect(array_keys($answer->json()))->toBe(['signedAt', 'wasSignedBefore'])
        ->and(PrescriptionPrivateConflict::query()->sole()->serious)->toBeTrue()
        ->and($version->record_words_enc)->not->toContain($hidden->number)
        ->and(DB::table('audit_logs')->pluck('after')->implode(' '))->not->toContain($hidden->number);
});

it('replaces the old version by the change, and only then', function (): void {
    ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk();
    Event::fake([PrescriptionReplaced::class]);
    RxFixtures::post("/console/prescriptions/{$this->id}/change", ['reason' => 'The dose was too high'])->assertCreated()->assertJsonPath('versionNo', 2);
    $old = PrescriptionVersion::query()->where('version_no', 1)->sole();
    expect($old->status)->toBe('signed');

    $draft = $this->getJson("/console/consults/{$this->consult->id}/prescription")->json('draft');
    expect($draft['lines'][0]['name'])->toBe($this->saved->json('lines.0.name'))
        ->and($draft['lines'][0]['key'])->not->toBe($this->saved->json('lines.0.key'));
    $this->saved = RxFixtures::save($this->consult, [[...$draft['lines'][0], 'days' => 3]], $draft['version'])->assertOk();
    ($this->sign)(['wordsHash' => ($this->hash)()])->assertOk();

    expect($old->refresh()->status)->toBe('superseded')
        ->and(Prescription::query()->sole()->status)->toBe('amended')
        ->and(Prescription::query()->sole()->currentVersion?->version_no)->toBe(2);
    Event::assertDispatchedTimes(PrescriptionReplaced::class, 1);
});
