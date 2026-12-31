<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AiServiceFake;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * The proposals of the AI beside the note and the prescription (plan-WP-20, routes of 20b; decisions 17 to 20 and 22): who sees them, what
 * the page is told in every state, what the doctor decides about a line, a new draft, and the text of the call.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    RxFixtures::rules(['paracetamol']);
    $this->ai = VisitAiFixtures::service();
    TalkFixtures::writes($this->ai);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->talk = TalkFixtures::on(VisitAiFixtures::visit($this->user, $this->person->id, $this->doctor->id));
    $this->at = "/console/consults/{$this->talk->consultId}/work/ai";
    $this->login = RosterFixtures::login($this->doctor);
    $this->ended = function (): void {
        $this->talk->piece('doctor');
        $this->talk->over();
    };
    OfficeFixtures::signIn($this->login, Surface::Console);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** @return array<string, mixed> what the page gets */
function workAi(): array
{
    app()->forgetScopedInstances();

    return test()->getJson(test()->at)->assertOk()->json();
}

/** @return array<string, mixed> the first line of a draft */
function workAi_line(string $kind = 'soap'): array
{
    return workAi()['drafts'][$kind]['items'][0];
}

/** @param  array<string, mixed>  $line */
function workAi_decide(array $line, ?string $decision): TestResponse
{
    app()->forgetScopedInstances();

    return test()->postJson(test()->at."/items/{$line['id']}/decision", ['decision' => $decision, 'version' => $line['version']]);
}

function workAi_again(string $kind = 'soap', ?string $key = null): TestResponse
{
    app()->forgetScopedInstances();

    return RxFixtures::post(test()->at."/drafts/{$kind}/again", [], $key);
}

it('gives the doctor each draft with its lines, how sure the AI is as a word, and what was said', function (): void {
    ($this->ended)();
    $page = workAi();

    expect(array_keys($page))->toBe(['state', 'practice', 'mayDecide', 'missingMinutes', 'notHeard', 'drafts', 'urls'])
        ->and($page)->toMatchArray(['state' => 'ready', 'practice' => true, 'mayDecide' => true, 'missingMinutes' => null,
            'urls' => ['transcript' => "{$this->at}/transcript", 'recording' => "/console/consults/{$this->talk->consultId}/recording"]])
        ->and($page['notHeard'])->toContain('allergies')->toContain('follow_up')
        ->and(array_keys($page['drafts']))->toBe(['soap', 'prescription', 'care_plan'])
        ->and($page['drafts']['soap'])->toMatchArray(['id' => AiDraft::query()->where('kind', 'soap')->sole()->id, 'state' => 'ready', 'againLeft' => 3])
        ->and($page['drafts']['soap']['items'][0])->toMatchArray(['section' => 'subjective', 'text' => TalkFixtures::NOTE, 'sure' => 'high', 'flags' => [], 'decision' => null, 'medicine' => null,
            'lines' => [['speaker' => 'doctor', 'atMs' => 1000, 'text' => TalkFixtures::SAID]]]);
    $this->getJson($this->at)->assertHeader('Cache-Control', 'no-store, private');
});

it('gives a medicine of the list as the editor of a prescription takes it, and one that is forbidden without it', function (): void {
    $found = Medicine::factory()->create(['brand_name' => 'Sample Parax', 'strength' => '500 mg']);
    Medicine::factory()->create(['brand_name' => 'Sample Zepam', 'generic_name' => 'diazepam']);
    DB::table('ingredients')->where('name', 'diazepam')->update(['never_remote' => true]);
    $this->ai->results['transcribe_track'] = ['segments' => [TalkFixtures::heard('Sample Parax for 5 days, Sample Zepam, Sample Nobody')]];
    $this->ai->results['rx_draft'] = ['items' => array_map(static fn (string $name): array => TalkFixtures::proposal('rx_item', $name, [1], TalkFixtures::medicine($name, days: 5, dose: '9')),
        ['Sample Parax', 'Sample Zepam', 'Sample Nobody']), 'not_heard' => []];
    ($this->ended)();
    [$parax, $never, $nobody] = array_column(workAi()['drafts']['prescription']['items'], 'medicine');

    expect($parax['hit'])->toMatchArray(['id' => $found->id, 'name' => 'SAMPLE PARAX', 'strength' => '500 mg'])
        ->and($parax)->toMatchArray(['heardName' => 'Sample Parax', 'byDoctor' => true, 'days' => 5, 'dose' => null, 'unclear' => ['dose'], 'says' => []])
        ->and($never['hit'])->toBeNull()->and($never['says'][0])->toHaveKeys(['bn', 'en'])->and($nobody['hit'])->toBeNull();
});

it('says how it stands when there is nothing to show', function (string $state): void {
    match ($state) {
        'running' => null,
        'not_recorded' => $this->talk->over(status: 'failed'),
        'hearing' => [$this->talk->sealed('doctor', 1, 'OggS', ['status' => 'sealing', 'file_id' => null, 'sha256' => null, 'sealed_at' => null, 'clear_deleted_at' => null]), $this->talk->over(status: 'processing')],
        'off' => [app(SetAiListening::class)->handle($this->user, $this->person->id, false), ($this->ended)()],
        'unavailable' => [AiServiceFake::setting('doctor.drafts', false), ($this->ended)()],
        'silent' => [$this->ai->results['transcribe_track'] = ['segments' => []], ($this->ended)()],
    };
    $page = workAi();

    expect($page['state'])->toBe($state)->and(array_merge(...array_values(array_column($page['drafts'], 'items'))))->toBe([]);
})->with(['running', 'not_recorded', 'hearing', 'off', 'unavailable', 'silent']);

it('shows two drafts when the third failed, and says so', function (): void {
    $this->ai->results['rx_draft'] = ['nonsense' => true];
    ($this->ended)();

    expect(array_map(static fn (array $one): string => $one['state'], workAi()['drafts']))->toBe(['soap' => 'ready', 'prescription' => 'failed', 'care_plan' => 'ready']);
});

it('says how many minutes are missing, never fewer than one', function (): void {
    $this->talk->piece('doctor');
    $this->talk->over(gapMs: 20_000, status: 'partial');

    expect(workAi()['missingMinutes'])->toBe(1);
});

it('writes a line in the access log when it shows words, and none while there is nothing', function (): void {
    $lines = fn (): int => DB::table('access_logs')->where('person_id', $this->person->id)->count();
    $before = $lines();
    workAi();
    expect($lines())->toBe($before);
    ($this->ended)();
    workAi();
    expect($lines())->toBe($before + 1);
    $this->getJson("{$this->at}/transcript")->assertOk();
    expect($lines())->toBe($before + 2);
});

it('is the same 404 for another doctor, for a consult that is not there, and for every address', function (): void {
    ($this->ended)();
    $line = workAi_line();
    $nobody = str_replace($this->talk->consultId, (string) Str::uuid(), $this->at);
    OfficeFixtures::signIn(RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Somebody Else')), Surface::Console);

    foreach ([$this->at, $nobody] as $at) {
        $this->getJson($at)->assertNotFound();
        $this->getJson("{$at}/transcript")->assertNotFound();
        $this->postJson("{$at}/items/{$line['id']}/decision", ['decision' => 'kept', 'version' => $line['version']])->assertNotFound();
        RxFixtures::post("{$at}/drafts/soap/again", [])->assertNotFound();
    }
    expect(AiDraftItem::query()->whereNotNull('decision')->count())->toBe(0);
});

/* What the doctor decides. */

it('keeps what the doctor did with a line, and lets them think again', function (): void {
    ($this->ended)();
    $line = workAi_line();
    $kept = workAi_decide($line, 'kept')->assertOk()->json();
    expect($kept)->toMatchArray(['id' => $line['id'], 'decision' => 'kept'])->and($kept['version'])->not->toBe($line['version'])
        ->and(AiDraftItem::query()->findOrFail($line['id'])->decided_at)->not->toBeNull();
    $undone = workAi_decide($kept, null)->assertOk()->json();

    expect($undone['decision'])->toBeNull()->and(workAi_line())->toMatchArray($undone);
});

it('R8: refuses the second of two windows that decide the same line', function (): void {
    ($this->ended)();
    $line = workAi_line();
    workAi_decide($line, 'kept')->assertOk();
    workAi_decide($line, 'removed')->assertConflict()->assertJsonPath('code', 'stale_write');

    expect(AiDraftItem::query()->findOrFail($line['id'])->decision)->toBe('kept');
});

it('takes no other word for a decision, and no line of a draft that is gone', function (): void {
    ($this->ended)();
    $line = workAi_line();
    workAi_decide($line, 'signed')->assertUnprocessable();
    workAi_decide(['id' => (string) Str::uuid(), 'version' => $line['version']], 'kept')->assertNotFound();
    AiDraft::query()->whereHas('items', fn ($q) => $q->whereKey($line['id']))->update(['status' => 'discarded']);
    workAi_decide($line, 'kept')->assertNotFound();
});

it('lets a closed consult be read and nothing be changed', function (): void {
    ($this->ended)();
    $line = workAi_line();
    $this->talk->closed();
    workAi_decide($line, 'kept')->assertConflict()->assertJsonPath('code', 'closed');
    workAi_again()->assertConflict()->assertJsonPath('code', 'closed');

    expect(workAi())->toMatchArray(['state' => 'ready', 'mayDecide' => false])->and(workAi_line()['text'])->toBe(TalkFixtures::NOTE);
});

/* A new one. */

it('writes one draft anew when the doctor asks, at most three times, and leaves the others', function (): void {
    ($this->ended)();
    $before = workAi();
    foreach ([2, 1, 0] as $left) {
        workAi_again()->assertAccepted();
        expect(workAi()['drafts']['soap']['againLeft'])->toBe($left);
    }
    workAi_again()->assertConflict()->assertJsonPath('code', 'draft_enough');
    $after = workAi();

    expect($after['drafts']['soap']['items'][0]['id'])->not->toBe($before['drafts']['soap']['items'][0]['id'])
        ->and($after['drafts']['care_plan'])->toBe($before['drafts']['care_plan'])
        ->and(DB::table('audit_logs')->where('action', 'ai.draft_asked_again')->count())->toBe(3);
});

it('counts one press once, and asks for none while the first is being written', function (): void {
    ($this->ended)();
    $key = (string) Str::uuid();
    workAi_again(key: $key)->assertAccepted();
    workAi_again(key: $key)->assertAccepted();
    expect(AiJob::query()->where('kind', 'soap_draft')->count())->toBe(2);
    $last = AiJob::query()->where('kind', 'soap_draft')->orderByDesc('id')->firstOrFail();
    AiJob::factory()->create([...$last->only(['kind', 'capability', 'vendor_id', 'consult_id', 'subject_type', 'subject_id']), 'status' => 'queued']);
    workAi_again()->assertConflict()->assertJsonPath('code', 'draft_running');
    expect(workAi()['drafts']['soap']['state'])->toBe('writing');
});

it('asks for nothing before the talk is heard, and knows no other draft', function (): void {
    workAi_again()->assertConflict()->assertJsonPath('code', 'draft_too_early');
    workAi_again('triage')->assertNotFound();
});

/* What was taken stays known. */

it('keeps the draft of the AI beside the prescription that took from it, and only one of the same consult', function (): void {
    ($this->ended)();
    $consult = Consult::query()->findOrFail($this->talk->consultId);
    $id = workAi()['drafts']['prescription']['id'];
    $saved = RxFixtures::save($consult, [], null, ['aiDraftId' => $id])->assertOk()->json();
    $version = PrescriptionVersion::query()->findOrFail(DB::table('prescription_versions')->value('id'));
    expect($version->ai_draft_id)->toBe($id);
    RxFixtures::save($consult, [], $saved['version'], ['aiDraftId' => AiDraft::factory()->forConsult()->create()->id])->assertUnprocessable()->assertJsonPath('code', 'draft_unknown');
    RxFixtures::save($consult, [], $saved['version'])->assertOk();

    expect($version->refresh()->ai_draft_id)->toBe($id);
});

/* The text of the call. */

it('gives the text of the call in its order, a hundred lines at a time', function (): void {
    $this->ai->results['transcribe_track'] = ['segments' => array_map(static fn (int $n): array => TalkFixtures::heard("Line {$n}", $n * 1000, $n * 1000 + 900), range(0, 119))];
    ($this->ended)();
    $first = $this->getJson("{$this->at}/transcript")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    $second = $this->getJson("{$this->at}/transcript?cursor=".urlencode($first['nextCursor']))->assertOk()->json();

    expect($first['practice'])->toBeTrue()->and($first['data'])->toHaveCount(100)->and($first['data'][1])->toMatchArray(['speaker' => 'doctor', 'atMs' => 1000, 'text' => 'Line 1'])
        ->and($second['data'])->toHaveCount(20)->and($second['nextCursor'])->toBeNull()->and($second['data'][19]['text'])->toBe('Line 119');
});

/* The page of the workspace. */

it('tells the page of the workspace where the proposals are', function (): void {
    ($this->ended)();
    app()->forgetScopedInstances();

    expect($this->withoutVite()->get("/console/consults/{$this->talk->consultId}/work")->assertOk()->viewData('page')['props']['consult']['urls']['ai'])->toBe($this->at);
});

it('asks as many questions of the database for fifty lines as for five', function (): void {
    ($this->ended)();
    $count = function (int $items): int {
        $this->ai->results['soap_draft'] = ['items' => array_map(static fn (int $n): array => TalkFixtures::proposal('subjective', 'A line', [1]), range(1, $items)), 'not_heard' => []];
        workAi_again()->assertAccepted();
        $asked = 0;
        DB::listen(function () use (&$asked): void {
            $asked++;
        });
        expect(workAi()['drafts']['soap']['items'])->toHaveCount($items);
        $now = $asked;

        return $now;
    };
    $five = $count(5);
    // The first listener goes on counting its own number.
    expect($count(50))->toBe($five);
});
