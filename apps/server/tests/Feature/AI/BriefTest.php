<?php

declare(strict_types=1);

use App\Modules\AI\Jobs\DueBriefsJob;
use App\Modules\AI\Jobs\PrepareVisitJob;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiServiceFake;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * The brief before the consult and the summary of the recording (plan-WP-20 decisions 11 to 13; FR-AID-01, FR-BKG-08, DC-05), from the
 * patient's words to the page of the doctor. The queue runs at once here, and the service is the stand-in.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->ai = VisitAiFixtures::service();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->booking = VisitAiFixtures::visit($this->user, $this->person->id, $this->doctor->id);
    // 14:15 in Dhaka: the consult begins in 45 minutes.
    $this->near = fn () => $this->clock->advance('135 minutes');
    $this->page = function (): ?array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);

        return OfficeFixtures::props("/console/bookings/{$this->booking->id}")['ai'];
    };
    $this->kinds = fn (): array => AiJob::query()->orderBy('id')->get()->map(fn (AiJob $job): string => "{$job->kind} {$job->status}")->all();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('makes the brief from the form and shows the doctor of the booking each line that names its source', function (): void {
    ($this->near)();
    $form = VisitAiFixtures::writes($this->booking);

    $draft = VisitAiFixtures::brief($this->booking);
    expect(($this->kinds)())->toBe(['pre_visit_brief succeeded'])->and($draft->for_doctor_id)->toBe($this->doctor->id)
        ->and($draft->items()->orderBy('sort')->get()->map(fn (AiDraftItem $item): array => [$item->section, $item->source_type, $item->source_id, $item->flags])->all())->toBe([
            ['complaint', 'form_field', $form->id, []], ['since', 'form_field', $form->id, []], ['other', null, null, ['no_source']],
        ]);

    expect(($this->page)())->toBe(['state' => 'ready', 'changed' => false, 'practice' => true, 'lines' => [
        ['section' => 'complaint', 'text' => VisitAiFixtures::LINE, 'sure' => 'high', 'sources' => [['type' => 'form_field', 'question' => 'q1']]],
        ['section' => 'since', 'text' => 'This week', 'sure' => 'medium', 'sources' => [['type' => 'form_field', 'question' => 'q2']]],
    ], 'voice' => [], 'minutesBefore' => null]);
});

it('fits the contract of the page', function (): void {
    ($this->near)();
    VisitAiFixtures::writes($this->booking);
    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);

    expect(BookingPagesContract::mismatchesFor('console/bookings/show', OfficeFixtures::props("/console/bookings/{$this->booking->id}")))->toBe([]);
});

it('tells the service a band of age and the words of the form, and no name, number, birth date or id of ours', function (): void {
    ($this->near)();
    VisitAiFixtures::writes($this->booking);

    $sent = $this->ai->calls[0]['body'];
    $inputs = json_decode($sent, true)['inputs'];
    expect($inputs['person'])->toBe(['age_band' => '18_to_39', 'sex' => 'female'])
        ->and($inputs['sources'][0])->toBe(['ref' => 's1', 'type' => 'form_field', 'label' => 'Main problem', 'text' => VisitAiFixtures::WROTE])
        ->and($sent)->toContain('"text":"this_week"');
    foreach ([$this->person->display_name, $this->person->id, $this->booking->id, $this->booking->number, $this->doctor->id, VisitAiFixtures::consult($this->booking), '1990-04-12'] as $known) {
        expect($sent)->not->toContain((string) $known);
    }
});

it('waits until the consult is near, and says when it comes', function (): void {
    VisitAiFixtures::writes($this->booking);
    expect(AiJob::query()->count())->toBe(0)->and(($this->page)())->toMatchArray(['state' => 'later', 'minutesBefore' => 60, 'lines' => []]);

    app()->call([new DueBriefsJob, 'handle']);
    expect(AiJob::query()->count())->toBe(0);

    ($this->near)();
    app()->call([new DueBriefsJob, 'handle']);
    expect(($this->kinds)())->toBe(['pre_visit_brief succeeded']);

    // Once, not every minute.
    app()->call([new DueBriefsJob, 'handle']);
    expect(AiJob::query()->count())->toBe(1);
});

it('sums up a recording at once, hangs the lines on it, and gives them to the brief as a source', function (): void {
    $note = VisitAiFixtures::speaks($this->booking);

    $summary = AiDraft::query()->sole();
    expect([$summary->kind, $summary->status, $summary->for_doctor_id])->toBe(['voice_note_summary', 'ready', $this->doctor->id])
        ->and($note->refresh()->summary_draft_id)->toBe($summary->id)
        ->and(AiDraftItem::query()->sole()->only(['section', 'text_enc', 'source_type', 'source_id']))
        ->toBe(['section' => 'summary', 'text_enc' => VisitAiFixtures::SAID, 'source_type' => 'voice_note', 'source_id' => $note->id])
        ->and($this->ai->said())->toBe(['PUT /v1/sounds', 'POST /v1/jobs', 'DELETE /v1/jobs']);
    expect(($this->page)())->toMatchArray(['state' => 'later', 'practice' => true,
        'voice' => [['section' => 'summary', 'text' => VisitAiFixtures::SAID, 'sure' => 'medium', 'sources' => [['type' => 'voice_note', 'question' => null]]]]]);

    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', 'Night cough', ['s1'])]];
    ($this->near)();
    app()->call([new DueBriefsJob, 'handle']);
    expect(($this->page)()['lines'])->toBe([['section' => 'complaint', 'text' => 'Night cough', 'sure' => 'high', 'sources' => [['type' => 'voice_note', 'question' => null]]]]);
});

it('makes a new brief when the form changes, and the words of the old one are gone', function (): void {
    ($this->near)();
    VisitAiFixtures::writes($this->booking);
    $old = VisitAiFixtures::brief($this->booking);
    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', 'Chest pain, today', ['s1'])]];
    VisitAiFixtures::writes($this->booking, ['q1' => 'Chest pain since today', 'q2' => 'today']);

    $old->refresh();
    expect([$old->status, $old->content_enc, $old->words_deleted_at !== null, $old->items()->count()])->toBe(['discarded', null, true, 0])
        ->and(($this->page)())->toMatchArray(['state' => 'ready', 'changed' => false])
        ->and(($this->page)()['lines'][0]['text'])->toBe('Chest pain, today');
});

it('says that the form has changed while the new brief is made, and shows the old one', function (): void {
    ($this->near)();
    VisitAiFixtures::writes($this->booking);
    $this->ai->running = 99;
    VisitAiFixtures::writes($this->booking, ['q1' => 'Chest pain since today', 'q2' => 'today']);

    $page = ($this->page)();
    expect([$page['state'], $page['changed'], $page['lines'][0]['text']])->toBe(['ready', true, VisitAiFixtures::LINE])
        ->and(($this->kinds)())->toBe(['pre_visit_brief succeeded', 'pre_visit_brief running']);
});

it('drops an answer that was made from older words, and asks again with the new ones', function (): void {
    ($this->near)();
    $this->ai->meanwhile = function (): void {
        $this->ai->meanwhile = null;
        DB::table('intake_forms')->update(['answers_enc' => encrypt(json_encode(['q1' => 'Chest pain since today']), false)]);
    };
    VisitAiFixtures::writes($this->booking);

    expect(AiJob::query()->orderBy('id')->get()->map(fn (AiJob $job): array => [$job->status, $job->error])->all())->toBe([['failed', 'input_changed'], ['succeeded', null]])
        ->and($this->ai->calls[2]['body'])->toContain('Chest pain since today')->and(($this->page)()['changed'])->toBeFalse();
});

it('throws the brief away when another doctor takes the booking, and makes one for them', function (): void {
    ($this->near)();
    VisitAiFixtures::writes($this->booking);
    $first = VisitAiFixtures::brief($this->booking);
    $second = RosterFixtures::doctor(['DUT'], 'Kamrul Islam');
    VisitAiFixtures::goesTo($this->booking->id, $second->id);
    $this->doctor = $second;

    // Nobody told us yet: the page shows nothing of the first one.
    Queue::fake();
    expect(($this->page)())->toMatchArray(['state' => 'making', 'lines' => []]);
    Queue::assertPushed(PrepareVisitJob::class);

    app()->call([new PrepareVisitJob($this->booking->id), 'handle']);
    expect([$first->refresh()->status, $first->content_enc])->toBe(['discarded', null]);
});

it('shows no line of a brief that heard a recording which is gone, also none that names only the form', function (): void {
    VisitAiFixtures::speaks($this->booking);
    ($this->near)();
    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', VisitAiFixtures::LINE, ['s1']), VisitAiFixtures::line('other', 'Night cough', ['s3'])]];
    VisitAiFixtures::writes($this->booking);
    expect(($this->page)()['lines'])->toHaveCount(2);

    // The note is gone and nobody has told us yet.
    VoiceNote::query()->delete();
    $this->ai->running = 99;
    $page = ($this->page)();
    expect($page)->toMatchArray(['state' => 'making', 'changed' => false, 'lines' => [], 'voice' => []])
        ->and(AiDraft::query()->where('kind', 'voice_note_summary')->sole()->content_enc)->toBeNull();
});

it('never shows a line whose source the AI made up, and keeps nothing of an answer of another form', function (): void {
    ($this->near)();
    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', VisitAiFixtures::LINE, ['s9'])]];
    VisitAiFixtures::writes($this->booking);
    expect(AiDraftItem::query()->sole()->flags)->toBe(['no_source'])->and(($this->page)())->toMatchArray(['state' => 'ready', 'lines' => []]);
    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', VisitAiFixtures::LINE, ['s1'])]];
    VisitAiFixtures::writes($this->booking, ['q1' => 'Fever and cough']);

    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('diagnosis', 'Pneumonia', ['s1'])]];
    VisitAiFixtures::writes($this->booking, ['q1' => 'Other words']);
    expect(AiJob::query()->orderByDesc('id')->first()->error)->toBe('bad_answer')->and(($this->page)()['lines'][0]['text'])->toBe(VisitAiFixtures::LINE);
});

it('asks for nothing when the patient wrote and said nothing', function (): void {
    ($this->near)();
    app()->call([new DueBriefsJob, 'handle']);

    expect(($this->page)())->toMatchArray(['state' => 'nothing', 'lines' => [], 'voice' => []])->and(AiJob::query()->count())->toBe(0);
});

it('says "unavailable" when the AI is stopped, and the page asks again only after the pause', function (): void {
    ($this->near)();
    AiServiceFake::setting('ai.vendor_mode', 'fake');
    $this->ai->error = 'adapter_failed';
    VisitAiFixtures::writes($this->booking);

    expect(($this->page)()['state'])->toBe('unavailable')->and(($this->page)()['state'])->toBe('unavailable')->and(AiJob::query()->count())->toBe(1);
    $this->ai->error = null;
    $this->clock->advance('61 seconds');
    ($this->page)();
    expect(($this->kinds)())->toBe(['pre_visit_brief failed', 'pre_visit_brief succeeded'])->and(($this->page)()['state'])->toBe('ready');
});

it('is whole without the AI: the office switched it off, or the login may not see it', function (): void {
    ($this->near)();
    VisitAiFixtures::writes($this->booking);
    AiServiceFake::setting('doctor.brief', false);
    expect(($this->page)())->toMatchArray(['state' => 'unavailable', 'lines' => []]);

    $permission = DB::table('permissions')->where('key', 'ai.consult_aids.read')->value('id');
    DB::table('role_permissions')->where('permission_id', $permission)->delete();
    app(PermissionSet::class)->flush();
    expect(($this->page)())->toBeNull();
});

/** The summary of recordings alone is closed. */
function briefWithoutSummary(string $how): void
{
    match ($how) {
        'switched off' => AiServiceFake::setting('doctor.voice_note_summary', false),
        'its vendor cannot hear' => DB::table('ai_vendors')->where('key', 'fake')->update(['capabilities' => '{llm}']),
    };
}

dataset('no summary', ['switched off', 'its vendor cannot hear']);

it('asks the switch and the stop of the summary for what the recording says, in the brief too', function (string $how): void {
    VisitAiFixtures::speaks($this->booking);
    ($this->near)();
    $this->ai->results['pre_visit_brief'] = ['lines' => [
        VisitAiFixtures::line('complaint', VisitAiFixtures::LINE, ['s1']), VisitAiFixtures::line('since', 'Since Monday, at night', ['s1', 's3']), VisitAiFixtures::line('other', 'Night cough', ['s3']),
    ]];
    VisitAiFixtures::writes($this->booking);
    $page = ($this->page)();
    expect($page['lines'])->toHaveCount(3)->and($page['voice'])->toHaveCount(1);

    briefWithoutSummary($how);
    $this->ai->calls = [];
    $page = ($this->page)();
    expect(array_column($page['lines'], 'text'))->toBe([VisitAiFixtures::LINE])->and($page['voice'])->toBe([])->and($page['changed'])->toBeTrue();

    // The page asked for a new brief, and that one was not told what the recording says.
    $sent = array_values(array_filter($this->ai->calls, fn (array $call): bool => $call['method'] === 'POST'));
    expect($sent)->toHaveCount(1)->and($sent[0]['body'])->toContain(VisitAiFixtures::WROTE)->not->toContain(VisitAiFixtures::SAID)->not->toContain('voice_note');
})->with('no summary');

it('says "unavailable" and not "nothing" when there is only a recording and nobody may sum it up', function (string $how): void {
    VisitAiFixtures::speaks($this->booking);
    briefWithoutSummary($how);
    ($this->near)();
    Queue::fake();

    expect(($this->page)())->toMatchArray(['state' => 'unavailable', 'lines' => [], 'voice' => []]);
    Queue::assertNotPushed(PrepareVisitJob::class);
})->with('no summary');

it('does not say that the brief is being made while the only recording cannot be heard', function (): void {
    $this->ai->error = 'bad_sound';
    ($this->near)();
    VisitAiFixtures::speaks($this->booking);

    expect(($this->page)())->toMatchArray(['state' => 'unavailable', 'lines' => [], 'voice' => []]);
});

it('shows the summary alone when only the brief is switched off', function (): void {
    VisitAiFixtures::speaks($this->booking);
    ($this->near)();
    VisitAiFixtures::writes($this->booking);
    AiServiceFake::setting('doctor.brief', false);

    $page = ($this->page)();
    expect($page)->toMatchArray(['state' => 'unavailable', 'practice' => true, 'lines' => []])->and(array_column($page['voice'], 'text'))->toBe([VisitAiFixtures::SAID]);
});

it('shows no line of a brief that knew an answer which was emptied, also when nobody told us', function (): void {
    ($this->near)();
    VisitAiFixtures::writes($this->booking);
    DB::table('intake_forms')->update(['answers_enc' => encrypt(json_encode(['q2' => 'this_week']), false)]);
    $this->ai->running = 99;

    expect(($this->page)())->toMatchArray(['state' => 'making', 'changed' => false, 'lines' => []]);
});
