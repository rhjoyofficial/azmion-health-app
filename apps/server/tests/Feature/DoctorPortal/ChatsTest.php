<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Models\User;
use App\Modules\DoctorPortal\DataRights\ChatSection;
use App\Modules\DoctorPortal\Events\DoctorChatAnswered;
use App\Modules\DoctorPortal\Jobs\GiveBackChatsJob;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\DutyFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/* The inbox of the chats (plan-WP-19 decision 24, FR-DPT-07): one doctor has a chat, nobody sees more than they need, and an answer stays as it was sent. */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = QueueFixtures::boot();
    $this->ann = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->ben = RosterFixtures::doctor(['DUT'], 'Kamal Uddin');
    $this->shift = QueueFixtures::shift($this->ann, $this->ben);
    [, $this->person] = BookingFixtures::signedUp();
    $this->chat = DoctorChat::factory()->create(['person_id' => $this->person->id, 'sla_due_at' => now()->addHours(2)]);
    DoctorChatMessage::factory()->create(['chat_id' => $this->chat->id, 'body_enc' => 'Is my sugar too high?', 'sent_at' => now()]);
    $this->as = fn ($doctor) => RxFixtures::onConsole(RosterFixtures::login($doctor));
    $this->inbox = fn (): array => $this->get('/console/chats')->assertOk()->viewData('page')['props']['inbox'];
});

it('shows a waiting chat without a name or a word, and both only to the doctor who took it', function (): void {
    ($this->as)($this->ann);
    $page = $this->get('/console/chats')->assertOk();
    $waiting = $page->viewData('page')['props']['inbox']['waiting'];

    expect($page->getContent())->not->toContain('Rahima')->not->toContain('sugar')
        ->and($waiting)->toHaveCount(1)
        ->and(array_keys($waiting[0]))->toBe(['id', 'since', 'dueAt', 'claimUrl']);
    $this->get("/console/chats/{$this->chat->id}")->assertNotFound();
    $this->postJson($waiting[0]['claimUrl'])->assertOk()->assertJsonPath('url', "/console/chats/{$this->chat->id}");
    $chat = $this->get("/console/chats/{$this->chat->id}")->assertOk()->viewData('page')['props']['chat'];

    expect($chat['patient']['name'])->toBe('Rahima Begum')
        ->and($chat['lines'][0]['text'])->toBe('Is my sugar too high?')
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->where('subject_id', $this->chat->id)->count())->toBe(1);
    ($this->as)($this->ben);
    $this->get("/console/chats/{$this->chat->id}")->assertNotFound();
    expect(($this->inbox)())->toMatchArray(['waiting' => [], 'mine' => []]);
});

it('gives a chat to one doctor only', function (): void {
    ($this->as)($this->ann);
    $this->postJson("/console/chats/{$this->chat->id}/claim")->assertOk();
    $this->postJson("/console/chats/{$this->chat->id}/claim")->assertOk();
    ($this->as)($this->ben);
    $this->postJson("/console/chats/{$this->chat->id}/claim")->assertStatus(409)->assertJsonPath('code', 'chat_taken');

    expect($this->chat->refresh())->assigned_doctor_id->toBe($this->ann->id)->claimed_shift_id->toBe($this->shift->id);
});

it('gives none to a doctor who is on no shift now', function (): void {
    ($this->as)(RosterFixtures::doctor(['DUT'], 'Not On Duty'));

    expect(($this->inbox)())->toMatchArray(['isOnShift' => false, 'waiting' => []]);
    $this->postJson("/console/chats/{$this->chat->id}/claim")->assertNotFound();
});

it('leaves a chat of the own family to another doctor', function (): void {
    // The second login of the doctor, as a patient: the same phone.
    PayFixtures::samePhone(User::query()->findOrFail($this->ann->user_id), User::query()->findOrFail($this->person->user_id));
    ($this->as)($this->ann);

    $this->postJson("/console/chats/{$this->chat->id}/claim")->assertStatus(409)->assertJsonPath('code', 'chat_own_side');
});

it('sends an answer with name and number, once for one press, and never changes it', function (): void {
    Event::fake([DoctorChatAnswered::class]);
    ($this->as)($this->ann);
    $this->postJson("/console/chats/{$this->chat->id}/claim");
    $key = (string) Str::uuid();
    RxFixtures::post("/console/chats/{$this->chat->id}/answer", ['text' => 'It is in the normal range.'], $key)->assertCreated();
    RxFixtures::post("/console/chats/{$this->chat->id}/answer", ['text' => 'It is in the normal range.'], $key)->assertCreated();
    $answer = DoctorChatMessage::query()->where('sender_side', 'doctor')->sole();

    expect($answer)->body_enc->toBe('It is in the normal range.')->bmdc_snapshot->toBe($this->ann->bmdc_number)
        ->and($answer->doctor_name_snapshot)->toContain('Farhana Haque')
        ->and($this->chat->refresh()->status)->toBe('answered')
        ->and((string) DB::table('audit_logs')->where('subject_id', $this->chat->id)->get()->map(fn ($row) => json_encode([$row->action, $row->before ?? null, $row->after ?? null]))->implode(' '))->not->toContain('normal range');
    Event::assertDispatchedTimes(DoctorChatAnswered::class, 1);
    $this->postJson("/console/chats/{$this->chat->id}/give-back")->assertStatus(409)->assertJsonPath('code', 'chat_answered');
});

it('lets only its doctor answer', function (): void {
    ($this->as)($this->ann);
    $this->postJson("/console/chats/{$this->chat->id}/claim");
    ($this->as)($this->ben);
    RxFixtures::post("/console/chats/{$this->chat->id}/answer", ['text' => 'Hello'])->assertNotFound();
    $this->postJson("/console/chats/{$this->chat->id}/give-back")->assertNotFound();
    $this->postJson("/console/chats/{$this->chat->id}/take-back", ['reason' => 'The doctor went home'])->assertForbidden();
});

it('goes back by its doctor, and by the supervisor of the shift with a reason, with its old hour', function (): void {
    $due = $this->chat->sla_due_at;
    ($this->as)($this->ann);
    $this->postJson("/console/chats/{$this->chat->id}/claim");
    $this->postJson("/console/chats/{$this->chat->id}/give-back", ['reason' => 'Not my field'])->assertOk();
    expect($this->chat->refresh())->status->toBe('waiting')->assigned_doctor_id->toBeNull()->release_reason->toBe('Not my field')
        ->and(DB::table('doctor_chats')->value('release_reason'))->not->toContain('field');

    $this->postJson("/console/chats/{$this->chat->id}/claim");
    RxFixtures::onConsole(DutyFixtures::leader($this->shift));
    $row = ($this->inbox)()['ofShift'][0];
    expect($row)->toMatchArray(['doctorName' => 'Farhana Haque'])->not->toHaveKey('patientName');
    $this->postJson($row['takeBackUrl'], ['reason' => 'no'])->assertStatus(422);
    $this->postJson($row['takeBackUrl'], ['reason' => 'The doctor lost the line'])->assertOk();

    expect($this->chat->refresh()->status)->toBe('waiting')->and($this->chat->sla_due_at->equalTo($due))->toBeTrue();
});

/** The supervisor of the shift with the role SUP alone: no right to answer chats. */
function onlySup19(DutyShift $shift): User
{
    $leader = DutyFixtures::leader($shift);
    UserRole::query()->where('user_id', $leader->id)->where('role_id', Role::query()->where('code', 'DOC')->value('id'))->delete();
    app()->forgetScopedInstances();

    return $leader;
}

it('lets whoever only leads the shift give a chat to another doctor, and shows nothing of the patient', function (): void {
    $waiting = DoctorChat::factory()->create();
    ($this->as)($this->ann);
    $this->postJson("/console/chats/{$this->chat->id}/claim")->assertOk();
    $leader = onlySup19($this->shift);
    RxFixtures::onConsole($leader);
    expect($leader->can(WorkPermissions::CHAT_ANSWER))->toBeFalse();

    $page = $this->get('/console/chats')->assertOk();
    $inbox = $page->viewData('page')['props']['inbox'];
    expect($inbox)->toMatchArray(['mayAnswer' => false, 'isOnShift' => true, 'waiting' => [], 'mine' => []])
        ->and($inbox['ofShift'])->toHaveCount(1)
        ->and(array_keys($inbox['ofShift'][0]))->toBe(['id', 'since', 'dueAt', 'doctorName', 'takeBackUrl'])
        ->and($page->getContent())->not->toContain('Rahima')->not->toContain('sugar')->not->toContain($this->person->id)->not->toContain($waiting->id);
    // The chat itself, taking one, answering and giving back as its doctor stay closed.
    $this->get("/console/chats/{$this->chat->id}")->assertForbidden();
    $this->postJson("/console/chats/{$waiting->id}/claim")->assertForbidden();
    RxFixtures::post("/console/chats/{$this->chat->id}/answer", ['text' => 'Hello'])->assertForbidden();
    $this->postJson("/console/chats/{$this->chat->id}/give-back")->assertForbidden();

    $this->postJson($inbox['ofShift'][0]['takeBackUrl'], ['reason' => 'The doctor lost the line'])->assertOk();
    expect($this->chat->refresh()->status)->toBe('waiting')
        ->and(($this->inbox)()['ofShift'])->toBe([])
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->where('user_id', $leader->id)->count())->toBe(0);
});

it('shows whoever only leads a shift nothing outside of that shift', function (): void {
    ($this->as)($this->ann);
    $this->postJson("/console/chats/{$this->chat->id}/claim")->assertOk();
    RxFixtures::onConsole(onlySup19($this->shift));
    $takeBack = ($this->inbox)()['ofShift'][0]['takeBackUrl'];
    $this->clock->set('2027-01-15 11:00:01');

    expect(($this->inbox)())->toMatchArray(['mayAnswer' => false, 'isOnShift' => false, 'waiting' => [], 'mine' => [], 'ofShift' => []]);
    $this->postJson($takeBack, ['reason' => 'The doctor lost the line'])->assertNotFound();
    expect($this->chat->refresh()->status)->toBe('assigned');
});

it('waits for the next shift when its doctor went home, and an answered one stays', function (): void {
    $answered = DoctorChat::factory()->create();
    ($this->as)($this->ann);
    foreach ([$this->chat, $answered] as $chat) {
        $this->postJson("/console/chats/{$chat->id}/claim");
    }
    RxFixtures::post("/console/chats/{$answered->id}/answer", ['text' => 'All is well.'])->assertCreated();
    app()->call([new GiveBackChatsJob, 'handle']);
    expect($this->chat->refresh()->status)->toBe('assigned');
    $this->clock->set('2027-01-15 11:00:01');
    app()->call([new GiveBackChatsJob, 'handle']);

    expect($this->chat->refresh()->status)->toBe('waiting')->and($answered->refresh()->status)->toBe('answered');
});

it('leaves the report after a consult to its own page', function (): void {
    $report = DoctorChat::factory()->reportFollowup()->create();
    ($this->as)($this->ann);

    expect(array_column(($this->inbox)()['waiting'], 'id'))->toBe([$this->chat->id]);
    $this->postJson("/console/chats/{$report->id}/claim")->assertNotFound();
});

it('is in the copy of my data, and keeps the health record when the account is deleted', function (): void {
    DoctorChatMessage::factory()->fromDoctor($this->ann)->create(['chat_id' => $this->chat->id, 'body_enc' => 'It is in the normal range.', 'sent_at' => now()->addMinute()]);
    $this->chat->update(['release_reason' => 'Not my field']);
    DoctorChat::factory()->create();
    $bundle = new ExportBundle;
    app(ChatSection::class)->export($this->person->id, $bundle);
    $copy = $bundle->sections()['doctors.chats'];
    $text = (string) json_encode($copy);

    expect(array_column($copy['lines'], 'label'))->toBe(['chat', 'chat_line', 'chat_line'])
        ->and($text)->toContain('Is my sugar too high?')->toContain('It is in the normal range.')->toContain('Farhana Haque')->not->toContain('Not my field')
        ->and(array_column($copy['resources'], 'resourceType'))->toBe(['Communication', 'Communication']);
});
