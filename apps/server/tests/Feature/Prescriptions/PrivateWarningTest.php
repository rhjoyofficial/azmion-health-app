<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;

/*
 * A private medicine that the patient has shown to ONE doctor (plan-WP-17 decision 17). This doctor is warned of it by name. What is stored
 * and signed says only "a medicine the patient has shown to the doctor", because our office and the next doctor read that record too. What
 * the doctor saw and answered is kept beside it, for this doctor and for the medical lead with a reason of their own.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol', 'loratadine']);
    array_map(IngredientFactory::named(...), ['paracetamol', 'loratadine']);
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$private] = RxFixtures::writing(person: $this->person);
    $this->hidden = RxFixtures::signed($private);
    DB::table('prescription_items')->where('version_id', $this->hidden->current_version_id)->pluck('name_snapshot')->each(fn (string $name) => $this->name = $name);
    RxFixtures::hide($this->hidden);
    [$this->consult, $this->doctor] = RxFixtures::writing(person: $this->person);
    $this->paper = RxFixtures::signed($this->consult);
    PeopleFixtures::web($this->user);
    $this->note = PrescriptionPrivateConflict::query()->sole();
    RxFixtures::post("/app/private-conflicts/{$this->note->id}/show", [])->assertNoContent();

    // The doctor changes the paper and answers what the page now says.
    RxFixtures::freshLogin($this->doctor);
    RxFixtures::post("/console/prescriptions/{$this->paper->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    $this->draft = PrescriptionVersion::query()->where('prescription_id', $this->paper->id)->where('status', 'draft')->sole();
    $this->saved = function (array $answers = []) {
        $version = $this->last ?? ETag::of('prescription_versions', $this->draft->id);
        $answer = RxFixtures::save($this->consult, [RxFixtures::lineInput(over: ['key' => $this->key ??= 'new-line'])], $version, ['answers' => $answers])->assertOk();
        $this->last = $answer->json('version');

        return $answer;
    };
    $this->reason = "I know about {$this->name}, she stops it today";
    $this->answered = function (): Prescription {
        $finding = ($this->saved)()->json('check.findings.0');
        $this->key = $finding['lineKey'];
        ($this->saved)([['key' => $finding['key'], 'text' => $this->reason]]);

        return $this->paper;
    };
    $this->sign = function (): PrescriptionVersion {
        ($this->answered)();
        RxFixtures::post("/console/prescriptions/{$this->paper->id}/sign", ['wordsHash' => RxFixtures::hash($this->consult, $this->last)])->assertOk();

        return PrescriptionVersion::query()->findOrFail((string) $this->paper->refresh()->current_version_id);
    };
    $this->silent = function (string $text): void {
        expect(mb_strtolower($text))->not->toContain(mb_strtolower($this->name))->not->toContain('paracetamol')->not->toContain($this->hidden->number)
            ->not->toContain($this->hidden->id)->not->toContain($this->note->hidden_item_id)->not->toContain('twice')->not->toContain('duplicate')->not->toContain('double');
    };
});

it('names the medicine to this doctor, once for each line, and keeps their own words for them', function (): void {
    ($this->answered)();
    $findings = ($this->saved)([['key' => ($this->saved)()->json('check.findings.0.key'), 'text' => $this->reason]])->json('check.findings');

    expect($findings)->toHaveCount(1)->and($findings[0]['text'])->toContain($this->name)->and($findings[0])->toMatchArray(['answer' => $this->reason, 'answered' => true, 'level' => 'serious']);
});

it('stores a sentence without the name, without a kind and a code that would let one guess', function (): void {
    ($this->sign)();
    $row = PrescriptionWarning::query()->where('version_id', $this->paper->current_version_id)->sole();

    expect($row->detail_enc)->toBe('This medicine may not go together with a medicine the patient has shown to the doctor.')
        ->and([$row->kind, $row->severity, $row->code, $row->acknowledged_by_doctor])->toBe(['interaction', 'serious', "shown:{$this->note->id}", true]);
    ($this->silent)(json_encode($row->makeVisible(['detail_enc', 'override_reason_enc'])->toArray(), JSON_THROW_ON_ERROR));
});

it('signs a record without the name, and the office reads none', function (string $role): void {
    $version = ($this->sign)();
    $record = app(PrescriptionWords::class)->readRecord((string) $version->record_words_enc);
    ($this->silent)(json_encode($record->warnings, JSON_THROW_ON_ERROR));

    $role === 'SUP' ? RxFixtures::supervisor(stepUp: false) : AccessFixtures::actor([$role], stepUp: false);
    $answer = test()->postJson(($role === 'SUP' ? '/console/office' : '/admin')."/prescriptions/{$this->paper->id}/read", ['reason' => 'The patient complains about it'])->assertOk();
    ($this->silent)(json_encode($answer->json('versions.0.record'), JSON_THROW_ON_ERROR));
    expect($answer->json('versions.0.record.warnings.0.code'))->toBe("shown:{$this->note->id}");
})->with(['SUP', 'ML']);

it('says nothing of it in the log, the notices and what the other side reads', function (): void {
    ($this->sign)();
    $audit = DB::table('audit_logs')->where('action', 'like', 'prescription.%')->get(['before', 'after', 'reason', 'context'])->toJson();
    ($this->silent)($audit);
    expect($audit)->not->toContain('she stops it');
});

it('keeps beside it what the doctor saw and answered, for the medical lead with a reason and a line of its own', function (): void {
    ($this->sign)();
    $url = "/admin/prescriptions/{$this->paper->id}/private-warnings";
    $why = ['reason' => 'The patient has become ill from it'];

    foreach (['ADM', 'OPS', 'FIN'] as $role) {
        AccessFixtures::actor([$role], stepUp: false);
        test()->postJson($url, $why)->assertForbidden();
    }
    $lead = AccessFixtures::actor(['ML'], stepUp: false);
    test()->postJson($url, ['reason' => 'why'])->assertStatus(422);
    expect(DB::table('audit_logs')->where('action', 'prescription.private_warnings_read')->count())->toBe(0);
    $rows = test()->postJson($url, $why)->assertOk()->json('warnings');

    expect($rows)->toHaveCount(1)->and($rows[0]['text'])->toContain($this->name)->and($rows[0]['reason'])->toBe($this->reason)->and($rows[0]['medicine'])->toBe($this->name)
        ->and(DB::table('audit_logs')->where('action', 'prescription.private_warnings_read')->sole())->toMatchObject(['actor_user_id' => $lead->id, 'reason' => $why['reason']])
        ->and(DB::table('access_logs')->where('basis', 'staff_permission')->where('user_id', $lead->id)->count())->toBe(1);
});

it('gives the signing doctor their own words again, and no other doctor', function (): void {
    ($this->sign)();
    RxFixtures::freshLogin($this->doctor);
    expect(RxFixtures::post("/console/prescriptions/{$this->paper->id}/private-warnings", [])->assertOk()->json('warnings.0.reason'))->toBe($this->reason);

    RxFixtures::freshLogin(RxFixtures::doctorOf(RxFixtures::ended()));
    RxFixtures::post("/console/prescriptions/{$this->paper->id}/private-warnings", [])->assertNotFound();
});

it('cannot be changed after the signature', function (string $what): void {
    ($this->sign)();
    schemaRefuses(fn () => DB::statement($what), 'frozen');
})->with(["UPDATE prescription_private_warnings SET reason_enc = 'x'", 'DELETE FROM prescription_private_warnings']);
