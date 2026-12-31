<?php

declare(strict_types=1);

use App\Modules\AI\Jobs\CountChangesJob;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Support\WhatChanged;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\Prescriptions\Events\ConsultClosed;
use App\Modules\Prescriptions\Support\SignedWords;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

/*
 * What the doctor made of the proposals (plan-WP-20 decision 21): counted once the consult is closed, the words locked, and shown to the
 * medical lead as numbers.
 */

afterEach(fn () => ApplyFixtures::forgetObjects());

/** @return array<string, mixed> */
function changes20_line(string $section, string $text, ?string $decision = null, ?string $medicineId = null, ?int $days = null): array
{
    return ['section' => $section, 'text' => $text, 'decision' => $decision, 'medicineId' => $medicineId, 'days' => $days];
}

it('counts a line that stands, one that was changed, one that was not taken and one of the doctor', function (): void {
    $changed = WhatChanged::between([
        changes20_line('subjective', 'Pain under the ribs', 'kept'),
        changes20_line('plan', 'Rest for a week', 'edited'),
        changes20_line('plan', 'Drink water', 'removed'),
        changes20_line('assessment', 'Gall bladder'),
    ], ['subjective' => "Pain  under the RIBS\nSince Monday", 'objective' => '', 'assessment' => '', 'plan' => 'Rest for three days']);

    expect($changed->counts())->toBe(['kept_count' => 1, 'edited_count' => 1, 'removed_count' => 2, 'added_count' => 1])
        ->and(array_column($changed->words()['items'], 'what'))->toBe(['kept', 'edited', 'removed', 'removed'])
        ->and($changed->words()['after']['plan'])->toBe('Rest for three days');
});

it('counts a medicine by what it is, and never one the doctor may have forbidden', function (): void {
    $changed = WhatChanged::between([
        changes20_line('rx_item', 'Same', 'kept', 'm1', 5), changes20_line('rx_item', 'Other days', 'kept', 'm2', 5),
        changes20_line('rx_item', 'Opened and left', 'kept', 'm3'), changes20_line('not_to_take', 'Forbidden', null, null), changes20_line('test', 'Ultrasound', 'kept'),
    ], ['medicines' => [['id' => 'm1', 'days' => 5], ['id' => 'm2', 'days' => 10], ['id' => 'm9', 'days' => 3], ['id' => null, 'days' => null]], 'test' => "Ultrasound\nBlood sugar"]);

    expect($changed->counts())->toBe(['kept_count' => 2, 'edited_count' => 1, 'removed_count' => 1, 'added_count' => 3]);
});

it('counts when the consult is closed, once, and locks the words', function (): void {
    $clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    $ai = VisitAiFixtures::service();
    TalkFixtures::writes($ai);
    [$user, $person] = BookingFixtures::signedUp();
    $talk = TalkFixtures::on(VisitAiFixtures::visit($user, $person->id, RosterFixtures::doctor(['DUT'], 'Farhana Haque')->id));
    $talk->piece('doctor');
    $talk->over();
    $draft = AiDraft::query()->where('kind', 'soap')->sole();
    $draft->items()->update(['decision' => 'kept', 'decided_at' => $clock->now()]);
    $note = ConsultNote::factory()->create(['consult_id' => $talk->consultId, 'subjective_enc' => TalkFixtures::NOTE, 'objective_enc' => null, 'assessment_enc' => 'Colic', 'plan_enc' => null]);
    $talk->closed();
    ConsultClosed::dispatch($talk->consultId, $clock->now());
    ConsultClosed::dispatch($talk->consultId, $clock->now());

    $diff = AiDraftDiff::query()->sole();
    expect($diff->only(['draft_id', 'final_type', 'final_id', 'kept_count', 'edited_count', 'removed_count', 'added_count']))
        ->toBe(['draft_id' => $draft->id, 'final_type' => 'consult_note', 'final_id' => $note->id, 'kept_count' => 1, 'edited_count' => 0, 'removed_count' => 0, 'added_count' => 1])
        ->and($diff->diff_enc['items'][0]['before'])->toBe(TalkFixtures::NOTE)
        ->and((string) DB::table('ai_draft_diffs')->value('diff_enc'))->not->toContain(TalkFixtures::NOTE);
});

it('counts nothing before the consult is closed', function (): void {
    AccessFixtures::boot();
    $draft = AiDraft::factory()->forConsult()->create(['kind' => 'soap']);
    AiDraftItem::factory()->create(['draft_id' => $draft->id]);
    ConsultNote::factory()->create(['consult_id' => $draft->consult_id]);
    app()->call([new CountChangesJob((string) $draft->consult_id), 'handle']);

    expect(AiDraftDiff::query()->count())->toBe(0);
});

it('reads a prescription only when it is signed', function (): void {
    RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    [$consult] = RxFixtures::treating();
    RxFixtures::save($consult, [RxFixtures::lineInput()])->assertOk();
    expect(app(SignedWords::class)->of($consult->id))->toBeNull();
});

/* The page of the medical lead. */

it('shows the medical lead the numbers of each doctor in a month, and nobody else', function (): void {
    $this->withoutVite();
    AccessFixtures::boot();
    $doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    foreach ([['soap', 3, '2027-01-03'], ['soap', 4, '2027-01-31 17:59:59'], ['soap', 9, '2027-01-31 18:00:00'], ['prescription', 1, '2027-01-10']] as [$kind, $kept, $at]) {
        $draft = AiDraft::factory()->forConsult()->create(['kind' => $kind, 'for_doctor_id' => $doctor->id]);
        AiDraftDiff::factory()->create(['draft_id' => $draft->id, 'computed_at' => $at, 'kept_count' => $kept, 'edited_count' => 1, 'removed_count' => 0, 'added_count' => 2, 'diff_enc' => ['items' => [['before' => 'Gall bladder']]]]);
    }
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    $page = OfficeFixtures::visit('/admin/ai/changes?month=2027-01')->assertOk();
    $props = $page->viewData('page')['props'];

    expect($props['rows'])->toBe([
        ['doctorName' => 'Dr. Farhana Haque', 'kind' => 'prescription', 'drafts' => 1, 'kept' => 1, 'edited' => 1, 'removed' => 0, 'added' => 2],
        ['doctorName' => 'Dr. Farhana Haque', 'kind' => 'soap', 'drafts' => 2, 'kept' => 7, 'edited' => 2, 'removed' => 0, 'added' => 4],
    ])->and($page->getContent())->not->toContain('Gall bladder')
        ->and(DB::table('audit_logs')->where('action', 'ai.changes_read')->count())->toBe(1);
    foreach (['OPS', 'FIN', 'CE'] as $role) {
        OfficeFixtures::signIn(AccessFixtures::staff([$role]));
        OfficeFixtures::visit('/admin/ai/changes')->assertForbidden();
    }
});
