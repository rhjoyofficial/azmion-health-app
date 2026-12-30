<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\Notify\Models\Notification;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Prescriptions\DataRights\PrescriptionsSection;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\VaultFixtures;

/*
 * Nothing about health leaks (plan-WP-17 decisions 17, 20 and "Privacy"). One prescription goes the whole way through the real doors: a
 * warning with an answer, the signature, a report and its answer, a change, a cancel. Then every table, every line of the log, every job and
 * every notice is read for the words that were typed. A new table or a new log line is read as well, without a change here.
 */

/** The tables that hold this word anywhere in a row, as the database would print it. @return list<string> */
function wp17_tables_with(string $word): array
{
    $tables = DB::table('information_schema.tables')->where('table_schema', 'public')->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name');

    return $tables->filter(fn (string $table): bool => DB::table($table, 't')->whereRaw('position(? in t::text) > 0', [$word])->exists())->values()->all();
}

it('leaves no word about health in a log line, a job, a notice or a table where somebody can read it, and tells the patient\'s side nothing of the doctor\'s part', function (): void {
    RxFixtures::bootWithRoles();
    Queue::fake();
    $lines = [];
    Log::listen(function ($line) use (&$lines): void {
        $lines[] = $line->message.' '.json_encode($line->context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    RxFixtures::rules(['paracetamol'], [['generic_name' => 'aspirin', 'list_tag' => 'O', 'on_violation' => 'warn', 'applies_when' => '{"pregnancy":true}', 'reason_en' => 'Ask.']]);
    array_map(IngredientFactory::named(...), ['paracetamol', 'aspirin']);
    [$user, $person] = PeopleFixtures::patient();
    [$consult, $doctor] = RxFixtures::writing(person: $person);

    $facts = ['allergies' => ['answer' => 'none', 'said' => []], 'pregnancy' => 'yes', 'weight' => ['kg' => null, 'not_known' => true], 'age_years' => 30];
    $over = ['diagnosis' => 'Zqxdiagnosis', 'adviceEn' => 'Zqxadvice', 'facts' => $facts];
    $first = RxFixtures::save($consult, [RxFixtures::lineInput('aspirin')], null, $over)->assertOk();
    $keys = array_column($first->json('check.findings') ?? [], 'key');
    expect($keys)->not->toBe([]);
    $answers = array_map(static fn (string $key): array => ['key' => $key, 'text' => 'Zqxanswer'], $keys);
    $saved = RxFixtures::save($consult, $first->json('lines'), $first->json('version'), [...$over, 'answers' => $answers])->assertOk();
    $id = $saved->json('prescriptionId');
    RxFixtures::post("/console/prescriptions/{$id}/sign", ['wordsHash' => RxFixtures::hash($consult, $saved->json('version'))])->assertOk();

    PeopleFixtures::web($user);
    RxFixtures::post("/app/consults/{$consult->id}/report", ['papers' => [VaultFixtures::item($person)->id], 'note' => 'Zqxnote'])->assertCreated();
    RxFixtures::freshLogin($doctor);
    RxFixtures::post('/console/reports/'.DoctorChat::query()->sole()->id.'/answer', ['text' => 'Zqxreply', 'offersVisit' => true])->assertNoContent();
    RxFixtures::post("/console/prescriptions/{$id}/cancel", ['reason' => 'Zqxcancel, she became ill'])->assertOk();

    foreach (['Zqxdiagnosis', 'Zqxanswer', 'Zqxnote', 'Zqxreply'] as $word) {
        expect(wp17_tables_with($word))->toBe([], $word);
    }
    // Advice, medicines and the reason of a cancel stand readable in the version (spec/02), and nowhere else: not in the audit log either.
    foreach (['Zqxadvice', 'Zqxcancel'] as $word) {
        expect(wp17_tables_with($word))->toBe(['prescription_versions'], $word);
    }
    expect(implode("\n", $lines))->not->toContain('Zqx')->not->toContain('aspirin');
    foreach (Queue::pushedJobs() as $jobs) {
        foreach ($jobs as $job) {
            expect(serialize($job['job']))->not->toContain('Zqx')->not->toContain('aspirin');
        }
    }
    foreach (DB::table('notifications')->pluck('id') as $notice) {
        $row = Notification::query()->findOrFail($notice);
        expect($row->title.' '.$row->body_enc.' '.json_encode($row->getAttributes()['data'] ?? null))->not->toContain('Zqx')->not->toContain('aspirin');
    }

    // What the doctor was told and warned of is on no page of the patient's side and in no copy.
    PeopleFixtures::web($user);
    [, $page] = PeopleFixtures::page("/app/prescriptions/{$id}");
    app(PrescriptionsSection::class)->export($person->id, $bundle = new ExportBundle);
    foreach ([$page, $bundle->sections()] as $what) {
        expect((string) json_encode($what))->toContain('Zqxdiagnosis')->not->toContain('Zqxanswer')->not->toMatch('/pregnan|warning|facts/i');
    }
});

it('writes into the audit log that a reason was given for a change or a cancel, for which version, and not a word of it', function (): void {
    RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$consult] = RxFixtures::writing();
    $paper = RxFixtures::signed($consult);
    $line = static fn (string $action): object => DB::table('audit_logs')->where('action', $action)->sole();

    RxFixtures::post("/console/prescriptions/{$paper->id}/change", ['reason' => 'Zqxchange, she became ill'])->assertCreated();
    $draft = DB::table('prescription_versions')->where('prescription_id', $paper->id)->where('version_no', 2)->sole();
    expect($line('prescription.change_started')->subject_id)->toBe($draft->id)->and($draft->amend_reason)->toBe('Zqxchange, she became ill')
        ->and(json_decode($line('prescription.change_started')->after, true)['reason_given'])->toBeTrue()
        ->and(wp17_tables_with('Zqxchange'))->toBe(['prescription_versions']);

    RxFixtures::post("/console/prescriptions/{$paper->id}/cancel", ['reason' => 'Zqxcancel, she became ill'])->assertOk();
    expect($line('prescription.cancelled')->subject_id)->toBe($paper->current_version_id)
        ->and(array_intersect_key(json_decode($line('prescription.cancelled')->after, true), ['status' => 0, 'reason_given' => 0]))->toBe(['status' => 'cancelled', 'reason_given' => true])
        ->and(wp17_tables_with('Zqxcancel'))->toBe(['prescription_versions']);
});
