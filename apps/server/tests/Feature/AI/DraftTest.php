<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\AI\Jobs\DueDraftsJob;
use App\Modules\AI\Jobs\WriteDraftsJob;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Prescriptions\Models\Medicine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiServiceFake;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * What the AI proposes to the doctor after the call (plan-WP-20 decisions 15 to 18 and 20): three drafts from the text of the call, each line
 * with the lines it stands on, a medicine only as our own list knows it. Nothing here is signed, and nothing goes to the patient.
 */

const DRAFT20_KINDS = ['soap_draft', 'rx_draft', 'care_plan_draft'];

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    RxFixtures::rules(['paracetamol']);
    $this->ai = VisitAiFixtures::service();
    TalkFixtures::writes($this->ai);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->booking = VisitAiFixtures::visit($this->user, $this->person->id, $this->doctor->id);
    $this->talk = TalkFixtures::on($this->booking);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** @return array<string, list<string>> kind => the ends of its tasks, the oldest first */
function draft20_tasks(): array
{
    return AiJob::query()->whereIn('kind', DRAFT20_KINDS)->orderBy('id')->get()->groupBy('kind')
        ->map(fn ($jobs): array => $jobs->map(fn (AiJob $job): string => $job->error ?? $job->status)->values()->all())->sortKeys()->all();
}

function draft20_of(string $kind): ?AiDraft
{
    return AiDraft::query()->with(['items' => fn ($items) => $items->orderBy('sort')])->where('consult_id', test()->talk->consultId)->where('kind', $kind)->where('status', 'ready')->first();
}

/** @param  list<array<string, mixed>>  $items */
function draft20_says(string $kind, array $items): void
{
    test()->ai->results[$kind] = ['items' => $items, 'not_heard' => []];
}

/** The doctor names one medicine in the call, with everything the draft has of it. @param array<string, mixed> $medicine */
function draft20_heard(array $medicine): AiDraftItem
{
    test()->ai->results['transcribe_track'] = ['segments' => [TalkFixtures::heard(implode(', ', array_filter(['Take '.$medicine['heard_name'], $medicine['strength'], $medicine['dose'], $medicine['times'], $medicine['days'] === null ? null : "{$medicine['days']} days"])))]];
    draft20_says('rx_draft', [TalkFixtures::proposal('rx_item', 'One medicine', [1], $medicine)]);
    test()->talk->piece('doctor');
    test()->talk->over();

    return draft20_of('prescription')?->items->sole() ?? throw new LogicException('no draft');
}

/* When they are written. */

it('writes the three drafts once, when the call is over and the last piece is heard', function (): void {
    $this->talk->piece('doctor');
    $this->talk->piece('patient');
    expect(draft20_tasks())->toBe([]);
    $this->talk->over();

    expect(draft20_tasks())->toBe(['care_plan_draft' => ['succeeded'], 'rx_draft' => ['succeeded'], 'soap_draft' => ['succeeded']]);
    $this->talk->over();
    app()->call([new DueDraftsJob, 'handle']);
    expect(AiJob::query()->whereIn('kind', DRAFT20_KINDS)->count())->toBe(3);

    $note = draft20_of('soap');
    $first = TranscriptSegment::query()->orderBy('start_ms')->orderBy('call_participant_id')->firstOrFail();
    expect($note->only(['person_id', 'for_doctor_id', 'status']))->toBe(['person_id' => $this->person->id, 'for_doctor_id' => $this->doctor->id, 'status' => 'ready'])
        ->and($note->items->sole()->only(['section', 'text_enc', 'confidence_bp', 'source_segment_ids', 'flags', 'decision']))
        ->toBe(['section' => 'subjective', 'text_enc' => TalkFixtures::NOTE, 'confidence_bp' => 9000, 'source_segment_ids' => [$first->id], 'flags' => [], 'decision' => null])
        ->and(draft20_of('prescription')?->items->sole()->section)->toBe('test')->and(draft20_of('care_plan')?->items->sole()->section)->toBe('advice');
});

it('gives the text in its order, who spoke, the band of the age and the sex, and nothing that names anybody', function (): void {
    $this->talk->piece('patient', 2);
    $this->talk->piece('doctor', 1);
    $this->talk->over();
    $sent = collect($this->ai->calls)->map(fn (array $call): mixed => json_decode($call['body'], true))->firstWhere('kind', 'soap_draft');

    expect(array_keys($sent['inputs']))->toBe(['person', 'lines', 'sources'])->and($sent['inputs']['sources'])->toBe([])
        ->and($sent['inputs']['lines'])->toBe([['n' => 1, 'speaker' => 'doctor', 'text' => TalkFixtures::SAID], ['n' => 2, 'speaker' => 'patient', 'text' => TalkFixtures::SAID]])
        ->and(array_keys($sent['inputs']['person']))->toBe(['age_band', 'sex'])
        ->and(json_encode($sent, JSON_THROW_ON_ERROR))->not->toContain($this->person->id)->not->toContain($this->talk->consultId);
});

it('waits for a piece that is still on its way, and says what is missing when it never comes', function (): void {
    $this->talk->piece('patient');
    $this->talk->sealed('doctor', 1, 'OggS', ['status' => 'sealing', 'file_id' => null, 'sha256' => null, 'sealed_at' => null, 'clear_deleted_at' => null]);
    $this->talk->over(gapMs: 240_000, status: 'processing');
    app()->call([new DueDraftsJob, 'handle']);
    expect(draft20_tasks())->toBe([]);
    $this->clock->advance('16 minutes');
    app()->forgetScopedInstances();
    app()->call([new DueDraftsJob, 'handle']);

    expect(draft20_tasks())->toHaveCount(3)->and(draft20_of('soap')->items->sole()->flags)->toBe(['missing_part'])
        ->and(json_decode((string) draft20_of('soap')->content_enc, true)['missing_ms'])->toBe(240_000);
});

it('counts a piece that nobody could hear as missing, once for two people', function (): void {
    $this->talk->piece('patient', 1);
    $this->ai->error = 'bad_sound';
    $this->talk->piece('patient', 2);
    $this->talk->piece('doctor', 2);
    $this->ai->error = null;
    $this->talk->over();
    app()->call([new DueDraftsJob, 'handle']);

    expect(json_decode((string) draft20_of('soap')->content_enc, true)['missing_ms'])->toBe(300_000);
});

it('finds a piece again that nobody was told about', function (): void {
    $this->talk->sealed('patient');
    $this->talk->over();
    app()->call([new DueDraftsJob, 'handle']);

    expect($this->talk->lines())->toHaveCount(1)->and(draft20_tasks())->toHaveCount(3);
});

/** Every minute, some minutes later. */
function draft20_later(): void
{
    test()->clock->advance('2 minutes');
    app()->forgetScopedInstances();
    app()->call([new DueDraftsJob, 'handle']);
}

it('writes the drafts anew for a piece that came after them, also when nobody was told about it', function (): void {
    $this->talk->piece('doctor');
    $this->talk->over();
    $this->clock->advance('2 minutes');
    $this->talk->sealed('patient');
    draft20_later();
    $twice = ['care_plan_draft' => ['succeeded', 'succeeded'], 'rx_draft' => ['succeeded', 'succeeded'], 'soap_draft' => ['succeeded', 'succeeded']];

    expect($this->talk->lines())->toHaveCount(2)->and(draft20_tasks())->toBe($twice);
    $asked = count($this->ai->said());
    draft20_later();
    // Nothing new: nobody is asked, and no job is made for it either.
    Queue::fake();
    draft20_later();
    Queue::assertNothingPushed();
    expect(draft20_tasks())->toBe($twice)->and($this->ai->said())->toHaveCount($asked);
});

it('writes the drafts anew for a late piece that was heard while the word to write them was lost', function (): void {
    $this->talk->piece('doctor');
    $this->talk->over();
    $this->clock->advance('2 minutes');
    $real = Bus::getFacadeRoot();
    Bus::fake([WriteDraftsJob::class]);
    $this->talk->piece('patient');
    Bus::assertDispatched(WriteDraftsJob::class);
    Bus::swap($real);
    expect($this->talk->lines())->toHaveCount(2)->and(draft20_tasks()['soap_draft'])->toBe(['succeeded']);

    draft20_later();
    expect(draft20_tasks()['soap_draft'])->toBe(['succeeded', 'succeeded']);
});

it('leaves a late piece alone once the consult is closed or somebody does not want it any more', function (string $why): void {
    $this->talk->piece('doctor');
    $this->talk->over();
    $this->clock->advance('2 minutes');
    $this->talk->sealed('patient');
    $why === 'closed' ? $this->talk->closed() : app(SetAiListening::class)->handle($this->user, $this->person->id, false);
    $asked = array_filter($this->ai->said(), fn (string $call): bool => $call === 'POST /v1/jobs');
    draft20_later();

    expect(array_filter($this->ai->said(), fn (string $call): bool => $call === 'POST /v1/jobs'))->toHaveCount(count($asked))
        ->and(DB::table('ai_jobs')->where('kind', 'soap_draft')->count())->toBe(1);
})->with(['closed', 'a no']);

it('writes nothing when there is no recording, when nothing was said, and when somebody does not want it', function (string $why): void {
    if ($why === 'silence') {
        $this->ai->results['transcribe_track'] = ['segments' => []];
        $this->talk->piece('patient');
    } elseif ($why === 'a no') {
        $this->talk->piece('patient');
        app(SetAiListening::class)->handle($this->user, $this->person->id, false);
    }
    $this->talk->over(status: $why === 'no recording' ? 'failed' : 'ready');
    app()->call([new DueDraftsJob, 'handle']);

    expect(AiDraft::query()->count())->toBe(0)->and(array_filter($this->ai->said(), fn (string $call): bool => $call === 'POST /v1/jobs'))->toHaveCount($why === 'no recording' ? 0 : 1);
})->with(['no recording', 'silence', 'a no']);

it('throws an answer away when the consult was closed while the AI wrote', function (): void {
    $this->talk->piece('patient');
    $this->ai->meanwhile = fn () => $this->talk->closed();
    $this->talk->over();

    expect(AiDraft::query()->count())->toBe(0)->and(array_unique(array_merge(...array_values(draft20_tasks()))))->toBe(['subject_gone']);
});

it('writes anew when more was heard, and leaves what the doctor has begun to take', function (): void {
    $this->talk->piece('patient', 1);
    $this->talk->over();
    $old = draft20_of('soap');
    draft20_of('care_plan')->items->sole()->update(['decision' => 'kept', 'decided_at' => $this->clock->now()]);
    // Behind the seconds the two pieces share.
    $this->ai->results['transcribe_track'] = ['segments' => [TalkFixtures::heard('And one thing more', 10_000, 12_000)]];
    $this->talk->piece('patient', 2);

    expect($old->refresh()->only(['status', 'content_enc']))->toBe(['status' => 'discarded', 'content_enc' => null])->and(draft20_of('soap')->id)->not->toBe($old->id)
        ->and(draft20_tasks())->toBe(['care_plan_draft' => ['succeeded'], 'rx_draft' => ['succeeded', 'succeeded'], 'soap_draft' => ['succeeded', 'succeeded']]);
});

it('lets one draft fail alone', function (): void {
    $this->ai->results['rx_draft'] = ['items' => [['advice' => 'x']], 'not_heard' => []];
    $this->talk->piece('patient');
    $this->talk->over();

    expect(draft20_tasks())->toBe(['care_plan_draft' => ['succeeded'], 'rx_draft' => ['bad_answer'], 'soap_draft' => ['succeeded']])
        ->and(draft20_of('soap'))->not->toBeNull()->and(draft20_of('prescription'))->toBeNull();
});

it('hangs on the switch of the drafts', function (): void {
    $this->talk->piece('patient');
    AiServiceFake::setting('doctor.drafts', false);
    $this->talk->over();

    expect(draft20_tasks())->toBe(['care_plan_draft' => ['switch_off'], 'rx_draft' => ['switch_off'], 'soap_draft' => ['switch_off']]);
});

/* What a line stands on. */

it('marks a line that names no line of this call, whatever number the AI made up', function (array $numbers, int $real, array $flags): void {
    draft20_says('soap_draft', [TalkFixtures::proposal('assessment', 'Something', $numbers)]);
    $this->talk->piece('patient');
    $this->talk->over();
    $item = draft20_of('soap')->items->sole();

    expect($item->source_segment_ids)->toHaveCount($real)->and($item->flags)->toBe($flags);
})->with([[[], 0, ['no_source']], [[2], 0, ['no_source']], [[999, 1, 1], 1, ['warning']], [[1, 1], 1, []]]);

it('refuses a part that does not belong to the draft', function (string $kind, string $section): void {
    draft20_says($kind, [TalkFixtures::proposal($section, 'Something', [1], $section === 'rx_item' ? TalkFixtures::medicine('X') : null)]);
    $this->talk->piece('patient');
    $this->talk->over();

    expect(draft20_tasks()[$kind])->toBe(['bad_answer']);
})->with([['soap_draft', 'rx_item'], ['rx_draft', 'advice'], ['care_plan_draft', 'assessment']]);

it('says what was not heard, and asks for a pregnancy only where one can be', function (string $sex, ?string $born, array $expected): void {
    DB::table('persons')->where('id', $this->person->id)->update(['sex' => $sex, 'birth_date' => $born]);
    $this->talk->piece('patient');
    $this->talk->over();

    expect(json_decode((string) draft20_of('soap')->content_enc, true)['not_heard'])->toBe($expected);
})->with([['female', '1995-01-01', ['allergies', 'pregnancy']], ['male', '1995-01-01', ['allergies']], ['female', '2022-01-01', ['allergies']]]);

/* Medicines: matched, never guessed. */

it('knows a medicine of our list, and fills in only what was said', function (): void {
    $medicine = Medicine::factory()->create(['brand_name' => 'Sample Parax', 'strength' => '500 mg']);
    $item = draft20_heard(TalkFixtures::medicine('sample  parax', days: 5));

    expect($item->flags)->toBe([])->and($item->structured_enc['medicine'])->toMatchArray([
        'heard_name' => 'sample  parax', 'strength' => null, 'dose' => null, 'times' => null, 'days' => 5, 'medicine_id' => $medicine->id, 'name' => 'SAMPLE PARAX',
    ]);
});

it('guesses no medicine that is not exactly on the list', function (string $heard): void {
    Medicine::factory()->create(['brand_name' => 'Sample Parax']);
    Medicine::factory()->create(['brand_name' => 'Sample Gone', 'is_active' => false]);
    $item = draft20_heard(TalkFixtures::medicine($heard));

    expect($item->flags)->toBe(['not_in_list'])->and($item->structured_enc['medicine'])->toMatchArray(['heard_name' => $heard, 'medicine_id' => null, 'name' => null]);
})->with(['Sample Para', 'Sample Paraxx', 'Sample Gone', 'Sample%', 'Sample_Parax']);

it('takes the strength that was said, and leaves the choice open when none was', function (?string $strength, ?string $chosen, array $flags): void {
    $ids = [];
    foreach (['120 mg', '180 mg'] as $one) {
        $ids[$one] = Medicine::factory()->create(['brand_name' => 'Sample Fexo', 'strength' => $one])->id;
    }
    $item = draft20_heard(TalkFixtures::medicine('Sample Fexo', $strength));

    expect($item->structured_enc['medicine']['medicine_id'])->toBe($chosen === null ? null : $ids[$chosen])->and($item->flags)->toBe($flags);
})->with([['120mg', '120 mg', []], [null, null, ['warning']], ['60 mg', null, ['warning']]]);

it('marks a medicine that may not be written after a call, before the doctor sees it', function (string $why): void {
    $medicine = Medicine::factory()->create(['brand_name' => 'Sample Never', 'generic_name' => 'diazepam']);
    $why === 'the list' ? DB::table('ingredients')->where('name', 'diazepam')->update(['never_remote' => true])
        : RxFixtures::rules([], [['generic_name' => 'diazepam', 'list_tag' => 'B2', 'on_violation' => 'refuse', 'applies_when' => '{}', 'reason_en' => 'Needs a visit']]);
    $item = draft20_heard(TalkFixtures::medicine('Sample Never', days: 100));

    expect($item->flags)->toBe(['not_allowed'])->and($item->structured_enc['medicine']['medicine_id'])->toBe($medicine->id)
        ->and($item->structured_enc['medicine']['says'][0])->toHaveKeys(['bn', 'en']);
})->with(['the list', 'a rule']);

it('does not call a medicine forbidden because nobody said for how long', function (): void {
    Medicine::factory()->create(['brand_name' => 'Sample Short', 'generic_name' => 'prednisolone']);
    RxFixtures::rules([], [['generic_name' => 'prednisolone', 'list_tag' => 'O', 'on_violation' => 'refuse', 'applies_when' => '{"max_days": 7}', 'reason_en' => 'Not for longer']]);

    expect(draft20_heard(TalkFixtures::medicine('Sample Short'))->flags)->toBe(['warning']);
});

it('warns of an allergy the profile knows', function (): void {
    Medicine::factory()->create(['brand_name' => 'Sample Parax']);
    PersonAllergy::factory()->create(['person_id' => $this->person->id, 'substance' => 'paracetamol']);

    expect(draft20_heard(TalkFixtures::medicine('Sample Parax', days: 3))->flags)->toBe(['warning']);
});
