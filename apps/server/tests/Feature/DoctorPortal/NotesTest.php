<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiDraft;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\Doctors\Models\Slot;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplyFixtures;
use Tests\Support\RxFixtures;

/*
 * The notes of the doctor (plan-WP-19 decision 9, FR-DPT-03): saved while they write, with the version the page knows; signed when the
 * doctor closes the consult; after that only a correction with a reason, which is a version of its own.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    [$this->consult, $this->doctor] = RxFixtures::writing();
});

/** @param  array<string, mixed>  $over */
function notesSave(Consult $consult, ?string $version = null, array $over = []): TestResponse
{
    return test()->putJson("/console/consults/{$consult->id}/notes", [
        'version' => $version, 'subjective' => 'Fever for three days', 'objective' => '', 'assessment' => '', 'plan' => '', ...$over,
    ]);
}

/** @param  array<string, mixed>  $over */
function notesCorrect(Consult $consult, ?string $version, array $over = []): TestResponse
{
    return RxFixtures::post("/console/consults/{$consult->id}/notes/correct", [
        'version' => $version, 'subjective' => 'Fever for four days', 'objective' => '', 'assessment' => '', 'plan' => '', 'reason' => 'She said four days, not three', ...$over,
    ]);
}

function notesClose(Consult $consult): void
{
    RxFixtures::post("/console/consults/{$consult->id}/close", ['kind' => 'no_prescription', 'reason' => 'The talk was enough for her'])->assertOk();
}

it('keeps the notes with their version, encrypted, and gives them back', function (): void {
    test()->getJson("/console/consults/{$this->consult->id}/notes")->assertOk()->assertJson(['version' => null, 'versionNo' => null, 'subjective' => '', 'mayWrite' => true, 'mayCorrect' => false]);
    $first = notesSave($this->consult)->assertOk();
    $second = notesSave($this->consult, $first->json('version'), ['plan' => 'Rest and fluids'])->assertOk();

    expect($second->json('version'))->not->toBe($first->json('version'))
        ->and($second->json('versionNo'))->toBe(1)
        ->and(ConsultNote::query()->sole()->plan_enc)->toBe('Rest and fluids')
        ->and(DB::table('consult_notes')->value('subjective_enc'))->not->toContain('Fever');
    test()->getJson("/console/consults/{$this->consult->id}/notes")->assertOk()
        ->assertJson(['version' => $second->json('version'), 'subjective' => 'Fever for three days', 'plan' => 'Rest and fluids', 'signedAt' => null]);
    expect(DB::table('access_logs')->where('person_id', $this->consult->person_id)->count())->toBeGreaterThan(0);
});

it('writes while the call runs and while the line is broken, and before it begins there is nothing to write', function (string $status, int $answer): void {
    $booking = Booking::factory()->create(['slot_id' => Slot::factory()->create(['doctor_id' => $this->consult->doctor_id])->id]);
    $consult = $status === 'waiting' ? Consult::factory()->create(['booking_id' => $booking->id, 'status' => 'waiting']) : Consult::factory()->inProgress()->create(['booking_id' => $booking->id]);
    if ($status === 'interrupted') {
        $consult->update(['status' => 'interrupted']);
    }

    notesSave($consult)->assertStatus($answer);
})->with(['it runs' => ['in_progress', 200], 'the line broke' => ['interrupted', 200], 'nobody called yet' => ['waiting', 404]]);

it('makes no row for notes without a word', function (): void {
    notesSave($this->consult, null, ['subjective' => "  \n "])->assertOk()->assertJson(['version' => null]);

    expect(ConsultNote::query()->count())->toBe(0);
});

it('refuses the older of two windows and loses nothing of the newer one', function (): void {
    $first = notesSave($this->consult)->assertOk();
    notesSave($this->consult, $first->json('version'), ['plan' => 'From window one'])->assertOk();

    notesSave($this->consult, $first->json('version'), ['plan' => 'From window two'])->assertStatus(409)->assertJson(['code' => 'stale_write']);
    notesSave($this->consult, null, ['plan' => 'From window three'])->assertStatus(409)->assertJson(['code' => 'stale_write']);
    expect(ConsultNote::query()->sole()->plan_enc)->toBe('From window one');
});

it('takes the draft of the AI only when it is one of this consult, and keeps it when a later save does not name it', function (): void {
    $draft = AiDraft::factory()->forConsult()->create(['consult_id' => $this->consult->id]);
    $other = AiDraft::factory()->forConsult()->create();

    notesSave($this->consult, null, ['ai_draft_id' => $other->id])->assertStatus(422)->assertJsonValidationErrors('ai_draft_id');
    $first = notesSave($this->consult, null, ['ai_draft_id' => $draft->id])->assertOk();
    notesSave($this->consult, $first->json('version'), ['plan' => 'Rest'])->assertOk();
    expect(ConsultNote::query()->sole()->ai_draft_id)->toBe($draft->id);
});

it('refuses more than it can hold and says which field', function (): void {
    notesSave($this->consult, null, ['plan' => str_repeat('ক', 20_001)])->assertStatus(422)->assertJsonValidationErrors('plan');
    notesSave($this->consult, null, ['plan' => str_repeat('ক', 20_000)])->assertOk();
});

it('signs the notes when the doctor closes, and nobody changes them after', function (): void {
    $saved = notesSave($this->consult)->assertOk();
    notesClose($this->consult);

    $note = ConsultNote::query()->sole();
    expect($note->signed_at)->not->toBeNull()
        ->and($note->signed_by_doctor_id)->toBe($this->consult->doctor_id)
        ->and($note->getAttribute('closed_unsigned_at'))->toBeNull();
    notesSave($this->consult, $saved->json('version'), ['plan' => 'Late'])->assertStatus(409)->assertJson(['code' => 'closed']);
    test()->getJson("/console/consults/{$this->consult->id}/notes")->assertJson(['mayWrite' => false, 'mayCorrect' => true]);
    expect(DB::table('audit_logs')->where('action', 'consult.notes_signed')->count())->toBe(1);
});

it('leaves no empty note behind when the doctor closes', function (): void {
    $saved = notesSave($this->consult)->assertOk();
    notesSave($this->consult, $saved->json('version'), ['subjective' => ''])->assertOk();
    notesClose($this->consult);

    expect(ConsultNote::query()->count())->toBe(0);
});

it('never signs in the name of a doctor when the office closes', function (): void {
    notesSave($this->consult)->assertOk();
    RxFixtures::supervisor();
    RxFixtures::post("/console/office/consults/{$this->consult->id}/close-for-doctor", ['reason' => 'The doctor is in hospital'])->assertOk();

    $note = ConsultNote::query()->sole();
    expect($note->signed_at)->toBeNull()->and($note->getAttribute('closed_unsigned_at'))->not->toBeNull();
    RxFixtures::onConsole($this->doctor);
    test()->getJson("/console/consults/{$this->consult->id}/notes")->assertOk()->assertJson(['mayWrite' => false, 'mayCorrect' => false, 'subjective' => 'Fever for three days'])
        ->assertJsonPath('closedUnsignedAt', fn (?string $at): bool => $at !== null);
    notesCorrect($this->consult, null)->assertStatus(409)->assertJson(['code' => 'closed_for_doctor']);
});

it('corrects a signed note with a reason, as a version of its own that is signed at once', function (): void {
    notesSave($this->consult)->assertOk();
    notesCorrect($this->consult, null)->assertStatus(409)->assertJson(['code' => 'not_closed']);
    notesClose($this->consult);
    $version = test()->getJson("/console/consults/{$this->consult->id}/notes")->json('version');

    notesCorrect($this->consult, $version, ['reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('reason');
    notesCorrect($this->consult, $version, ['subjective' => 'Fever for three days'])->assertStatus(422)->assertJson(['code' => 'nothing_changed']);
    $answer = notesCorrect($this->consult, $version)->assertOk()->assertJson(['versionNo' => 2, 'subjective' => 'Fever for four days', 'reason' => 'She said four days, not three']);
    notesCorrect($this->consult, $version, ['plan' => 'Another'])->assertStatus(409)->assertJson(['code' => 'stale_write']);

    expect($answer->json('older'))->toHaveCount(1)
        ->and($answer->json('older.0.subjective'))->toBe('Fever for three days')
        ->and(ConsultNote::query()->whereNull('signed_at')->count())->toBe(0)
        ->and(DB::table('consult_notes')->where('version_no', 2)->value('amend_reason'))->not->toContain('four days')
        ->and(DB::scalar("SELECT string_agg(line::text, ' ') FROM audit_logs line WHERE action LIKE 'consult.notes%'"))->not->toContain('days');
});

it('takes a first note after the closing with a reason too', function (): void {
    notesClose($this->consult);

    notesCorrect($this->consult, null)->assertOk()->assertJson(['versionNo' => 1, 'reason' => 'She said four days, not three']);
    expect(ConsultNote::query()->sole()->signed_at)->not->toBeNull();
});

it('is closed to everybody but the doctor of the consult, and after the days of reading to them too', function (): void {
    $url = "/console/consults/{$this->consult->id}/notes";
    notesSave($this->consult)->assertOk();
    $this->clock->advance('400 days');
    RxFixtures::freshLogin($this->doctor);
    test()->getJson($url)->assertNotFound();
    notesSave($this->consult)->assertNotFound();
    notesCorrect($this->consult, null)->assertNotFound();

    ApplyFixtures::signIn(ApplyFixtures::doctor());
    test()->getJson($url)->assertNotFound();
    notesSave($this->consult)->assertNotFound();
    notesCorrect($this->consult, null)->assertNotFound();
    expect(ConsultNote::query()->count())->toBe(1);
});
