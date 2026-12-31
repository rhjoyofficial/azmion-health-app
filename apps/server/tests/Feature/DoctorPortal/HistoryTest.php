<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Prescriptions\Models\Prescription;
use Database\Factories\DoctorPortal\ConsultNoteFactory;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplyFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\VaultFixtures;

/*
 * The history of a patient beside a consult (plan-WP-19 decisions 6 to 8, FR-DPT-02): opened by the consult each time, without the papers
 * the person hides from this doctor and without a word about them, and with one line in the access log for every opening.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    // An older consult with another doctor: a signed note and a signed prescription.
    [$this->older, $this->otherDoctor] = RxFixtures::writing();
    $this->person = Person::query()->findOrFail($this->older->person_id);
    $this->olderPaper = RxFixtures::signed($this->older);
    $this->clock->advance('1 day');
    [$this->consult, $this->doctor] = historyConsult($this->person);
    $this->url = "/console/consults/{$this->consult->id}/history";
});

/** @return array{0: Consult, 1: User} a consult of this person whose call is over, its doctor signed in */
function historyConsult(Person $person): array
{
    $doctor = ApplyFixtures::doctor();
    $booking = Booking::factory()->create(['person_id' => $person->id, 'slot_id' => Slot::factory()->create(['doctor_id' => $doctor->id])->id]);
    $consult = Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]);
    $consult->update(['status' => 'ended', 'ended_at' => app(Clock::class)->now(), 'service_outcome' => 'enough']);
    RxFixtures::ticked($consult);
    RxFixtures::callOver($consult);
    $login = User::query()->findOrFail($doctor->user_id);
    RxFixtures::freshLogin($login);

    return [$consult->refresh(), $login];
}

function historyNote(Consult $consult, string $words): ConsultNote
{
    $note = ConsultNote::factory()->create(['consult_id' => $consult->id, 'subjective_enc' => $words, 'objective_enc' => null, 'assessment_enc' => null, 'plan_enc' => null]);
    $note->update(ConsultNoteFactory::signature($note));

    return $note;
}

function historyHide(string $type, string $id, Person $person, ?string $fromUserId = null): void
{
    PrivacyRule::factory()->create(['person_id' => $person->id, 'item_type' => $type, 'item_id' => $id, 'hidden_from_user_id' => $fromUserId]);
    app()->forgetScopedInstances();
}

it('shows the profile, the medicines, the prescriptions, the signed notes and the papers of the patient', function (): void {
    PersonAllergy::factory()->create(['person_id' => $this->person->id, 'substance' => 'Penicillin']);
    PersonCondition::factory()->create(['person_id' => $this->person->id, 'text_enc' => 'Asthma']);
    historyNote($this->older, 'Cough at night');
    ConsultNote::factory()->create(['consult_id' => $this->consult->id, 'subjective_enc' => 'Not signed yet']);
    $paper = VaultFixtures::item($this->person, ['title' => 'Blood report', 'occurred_on' => '2026-08-01']);

    $page = test()->getJson($this->url)->assertOk();
    expect($page->json('profile.allergies.0.words'))->toBe('Penicillin')
        ->and($page->json('profile.conditions.0.words'))->toBe('Asthma')
        ->and($page->json('running.0.number'))->toBe($this->olderPaper->number)
        ->and($page->json('prescriptions.data'))->toHaveCount(1)
        ->and($page->json('prescriptions.data.0'))->toMatchArray(['id' => $this->olderPaper->id, 'number' => $this->olderPaper->number, 'diagnosis' => 'Fever'])
        ->and($page->json('prescriptions.data.0.doctor'))->toBeString()
        ->and($page->json('notes.data.0.subjective'))->toBe('Cough at night')
        ->and($page->json('papers.data.0'))->toMatchArray(['id' => $paper->id, 'title' => 'Blood report', 'on' => '2026-08-01'])
        ->and($page->content())->not->toContain('Not signed yet');
});

it('leaves out what is hidden from this doctor, without a word about it', function (string $whom): void {
    $from = $whom === 'everybody' ? null : $this->doctor->id;
    historyNote($this->older, 'Cough at night');
    historyHide('consult', $this->older->id, $this->person, $from);
    historyHide('prescription', $this->olderPaper->id, $this->person, $from);
    $paper = VaultFixtures::item($this->person, ['title' => 'A secret report']);
    historyHide('vault_item', $paper->id, $this->person, $from);

    $page = test()->getJson($this->url)->assertOk();
    expect($page->json('prescriptions.data'))->toBe([])->and($page->json('notes.data'))->toBe([])->and($page->json('papers.data'))->toBe([])->and($page->json('running'))->toBe([])
        ->and($page->content())->not->toContain('hidden')->not->toContain('secret');
    test()->getJson("{$this->url}/papers/{$paper->id}")->assertNotFound();
    test()->getJson("{$this->url}/prescriptions/{$this->olderPaper->id}")->assertNotFound();
})->with(['everybody', 'this doctor']);

it('still shows what is hidden from somebody else', function (): void {
    historyHide('prescription', $this->olderPaper->id, $this->person, $this->otherDoctor->id);

    expect(test()->getJson($this->url)->assertOk()->json('prescriptions.data'))->toHaveCount(1);
});

it('hides the prescription of a hidden consult as well', function (): void {
    historyHide('consult', $this->older->id, $this->person);

    $page = test()->getJson($this->url)->assertOk();
    expect($page->json('prescriptions.data'))->toBe([])->and($page->json('running'))->toBe([])->and($page->content())->not->toContain($this->olderPaper->number);
    test()->getJson("{$this->url}/prescriptions/{$this->olderPaper->id}")->assertNotFound();
});

it('shows a prescription in its own list and never a second time as a paper, so that a hidden consult hides it whole', function (): void {
    $page = DB::table('vault_items')->where('person_id', $this->person->id)->whereNotNull('prescription_version_id')->sole();

    expect(test()->getJson($this->url)->assertOk()->json('papers.data'))->toBe([]);
    test()->getJson("{$this->url}/papers/{$page->id}")->assertNotFound();
});

it('writes one line in the access log for every opening, and one for each opened paper', function (): void {
    $lines = fn (): int => DB::table('access_logs')->where('person_id', $this->person->id)->where('user_id', $this->doctor->id)->where('basis', 'consult')->count();
    test()->getJson($this->url)->assertOk();
    expect($lines())->toBe(1);
    $paper = VaultFixtures::item($this->person, ['title' => 'Blood report']);
    test()->getJson("{$this->url}/papers/{$paper->id}")->assertOk()->assertJson(['title' => 'Blood report', 'pages' => []]);
    test()->getJson("{$this->url}/prescriptions/{$this->olderPaper->id}")->assertOk()->assertJsonPath('words.diagnosis', 'Fever');
    expect($lines())->toBe(3)
        ->and(DB::table('access_logs')->where('subject_type', 'vault_items')->where('subject_id', $paper->id)->count())->toBe(1);
});

it('asks for the consult each time: another doctor, an old consult and a cancelled booking are the same 404', function (): void {
    ApplyFixtures::signIn(ApplyFixtures::doctor());
    test()->getJson($this->url)->assertNotFound();

    RxFixtures::freshLogin($this->doctor);
    Booking::query()->whereKey($this->consult->booking_id)->update(['status' => 'cancelled']);
    test()->getJson($this->url)->assertNotFound();
    test()->getJson("{$this->url}/papers")->assertNotFound();
});

it('is closed after the days of reading', function (): void {
    RxFixtures::post("/console/consults/{$this->consult->id}/close", ['kind' => 'no_prescription', 'reason' => 'The talk was enough for her'])->assertOk();
    $this->clock->advance('60 days');
    RxFixtures::freshLogin($this->doctor);

    test()->getJson($this->url)->assertNotFound();
    test()->getJson("{$this->url}/notes")->assertNotFound();
});

it('answers nothing about a person who is switched off, and nothing about a paper of somebody else', function (): void {
    $strange = VaultFixtures::item(Person::factory()->create());
    test()->getJson("{$this->url}/papers/{$strange->id}")->assertNotFound();
    test()->getJson("{$this->url}/prescriptions/".Prescription::factory()->create()->id)->assertNotFound();

    DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => $this->clock->now()]);
    test()->getJson($this->url)->assertNotFound();
});

it('goes on from where a list ended', function (): void {
    foreach (range(1, 21) as $day) {
        VaultFixtures::item($this->person, ['title' => "Paper {$day}", 'occurred_on' => sprintf('2026-07-%02d', $day)]);
    }
    $first = test()->getJson($this->url)->assertOk()->json('papers');
    expect($first['data'])->toHaveCount(20)->and($first['data'][0]['title'])->toBe('Paper 21')->and($first['nextCursor'])->toBeString();

    $rest = test()->getJson("{$this->url}/papers?cursor={$first['nextCursor']}")->assertOk()->json();
    expect($rest['data'])->toHaveCount(1)->and($rest['data'][0]['title'])->toBe('Paper 1')->and($rest['nextCursor'])->toBeNull();
    test()->getJson("{$this->url}/secrets")->assertNotFound();
});

it('gives the newest version of a note that was corrected', function (): void {
    historyNote($this->older, 'Cough at night');
    $second = ConsultNote::factory()->create(['consult_id' => $this->older->id, 'version_no' => 2, 'subjective_enc' => 'Cough by day', 'amend_reason' => 'A slip']);
    $second->update(ConsultNoteFactory::signature($second));

    $notes = test()->getJson($this->url)->assertOk()->json('notes.data');
    expect($notes)->toHaveCount(1)->and($notes[0]['subjective'])->toBe('Cough by day');
});
