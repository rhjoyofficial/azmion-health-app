<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Models\User;
use App\Modules\DoctorPortal\DataRights\ChatSection;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AiServiceFake;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperPagesContract;
use Tests\Support\HelperScene;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/*
 * A talk goes to a doctor on duty (plan-WP-21 decisions 14 to 16): only when a doctor is there, only the lines the person left ticked and never a
 * word of the helper as if it were theirs, with the level that nobody can leave out. The answer is read by whoever may act for the person.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->scene = HelperScene::signedUp();
    $this->ann = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->shift = QueueFixtures::shift($this->ann);
    $this->scene->open();
    $this->send = fn (?array $lines = null, ?User $as = null): TestResponse => $this->scene->call('POST', "talks/{$this->scene->talkId}/send",
        ['lines' => $lines ?? send21_mine($this->scene)], $as);
});

/** @return list<string> the ids of the lines the person wrote */
function send21_mine(HelperScene $scene): array
{
    return DB::table('ai_chat_messages')->where('session_id', $scene->talkId)->where('role', 'user')->orderBy('sent_at')->pluck('id')->all();
}

/** @return list<array<string, mixed>> */
function send21_cases(): array
{
    return DB::table('doctor_chats')->orderBy('created_at')->get(['id', 'person_id', 'origin', 'status', 'ai_chat_session_id', 'fee_taka'])->map(fn (object $row): array => (array) $row)->all();
}

/** @return array<string, mixed> the case as the doctor sees it */
function send21_atTheDoctor(object $test, string $chatId): array
{
    RxFixtures::onConsole(RosterFixtures::login($test->ann));
    $test->postJson("/console/chats/{$chatId}/claim")->assertOk();

    return $test->get("/console/chats/{$chatId}")->assertOk()->viewData('page')['props']['chat'];
}

function send21_visit(User $as, string $chatId): TestResponse
{
    app()->forgetScopedInstances();
    PeopleFixtures::web($as);

    return PeopleFixtures::visit("/app/doctor-chats/{$chatId}");
}

/** @return array<string, mixed> */
function send21_page(User $as, string $chatId): array
{
    return send21_visit($as, $chatId)->assertOk()->viewData('page')['props']['chat'];
}

it('sends the ticked lines, the level and nothing the helper said', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $this->scene->say('Which dose is right for me?');
    $chatId = ($this->send)([send21_mine($this->scene)[0]])->assertCreated()->json('id');
    $chat = send21_atTheDoctor($this, $chatId);

    expect(send21_cases())->toBe([['id' => $chatId, 'person_id' => $this->scene->person->id, 'origin' => 'ai_helper', 'status' => 'assigned', 'ai_chat_session_id' => $this->scene->talkId, 'fee_taka' => 0]])
        ->and(array_map(fn (array $line): array => [$line['side'], $line['text']], $chat['lines']))->toBe([['patient', 'Can I stop taking my tablets?']])
        ->and($chat['helperLevel'])->toBe('normal')
        ->and(DB::table('audit_logs')->where('action', 'doctor_chat.sent')->where('subject_id', $chatId)->count())->toBe(1)
        ->and((string) DB::table('audit_logs')->where('subject_id', $chatId)->selectRaw("string_agg(audit_logs::text, ' ') AS t")->value('t'))->not->toContain('tablets');
});

it('tells the doctor of a danger also when the person left that line out, and asks for a faster answer', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $this->scene->say(HelperScene::DANGER);
    $chatId = ($this->send)([send21_mine($this->scene)[0]])->assertCreated()->json('id');
    $due = DB::table('doctor_chats')->where('id', $chatId)->selectRaw('round(extract(epoch FROM sla_due_at - created_at) / 60) AS minutes')->value('minutes');

    expect((int) $due)->toBe(10)->and(send21_atTheDoctor($this, $chatId)['helperLevel'])->toBe('danger');
});

it('says in the talk that it was sent, and opens the same case when it is pressed again', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $chatId = ($this->send)()->assertCreated()->json('id');
    ($this->send)()->assertCreated()->assertJsonPath('id', $chatId);
    $talk = $this->scene->call('GET', "talks/{$this->scene->talkId}")->json();

    expect(send21_cases())->toHaveCount(1)->and($this->scene->kinds())->toBe(['question', 'refused', 'sent'])
        ->and($talk['doctor'])->toBe(['canSend' => true, 'isOnDuty' => true, 'feeTaka' => 0, 'chatId' => $chatId, 'fee' => null])
        ->and(HelperPagesContract::mismatches('HelperTalk', $talk))->toBe([]);
});

it('never puts the name of a medicine from a prescription into the case', function (): void {
    $paper = RxFixtures::signedFor($this->scene->person->id, 'amoxicillin');
    $item = DB::table('prescription_items')->where('version_id', $paper->current_version_id)->first(['id', 'name_snapshot']);
    $this->scene->call('POST', "talks/{$this->scene->talkId}/messages", ['medicine' => $item->id, 'clientKey' => (string) Str::uuid7()])->assertCreated();
    $chat = send21_atTheDoctor($this, ($this->send)()->assertCreated()->json('id'));

    expect($chat['lines'][0]['text'])->toBe(__('helper_replies.a_medicine', [], 'en'))->and(json_encode($chat))->not->toContain($item->name_snapshot);
});

it('sends nothing without a line of the person', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $helper = DB::table('ai_chat_messages')->where('role', 'assistant')->value('id');

    foreach ([[], [$helper], [(string) Str::uuid7()], ['tablets']] as $lines) {
        expect(($this->send)($lines)->status())->toBe(422);
    }
    expect(send21_cases())->toBe([]);
});

it('sends nothing with the switch off or without a doctor on duty, and says so before', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    AiServiceFake::setting('helper.own_condition_to_duty_doctor', false);
    ($this->send)()->assertStatus(409)->assertJsonPath('code', 'helper_send_off');
    expect($this->scene->call('GET', "talks/{$this->scene->talkId}")->json('doctor'))->toBe(['canSend' => false, 'isOnDuty' => false, 'feeTaka' => 0, 'chatId' => null, 'fee' => null]);

    AiServiceFake::setting('helper.own_condition_to_duty_doctor', true);
    DB::table('duty_shift_members')->update(['checked_out_at' => now()]);
    ($this->send)()->assertStatus(409)->assertJsonPath('code', 'helper_nobody_on_duty');
    expect($this->scene->call('GET', "talks/{$this->scene->talkId}")->json('doctor'))->toBe(['canSend' => true, 'isOnDuty' => false, 'feeTaka' => 0, 'chatId' => null, 'fee' => null])
        ->and(send21_cases())->toBe([]);
});

it('counts the talks of a day, but never one with a danger', function (): void {
    AiServiceFake::setting('ai.helper.sends_per_day', 1);
    $this->scene->say('Can I stop taking my tablets?');
    ($this->send)()->assertCreated();
    $this->scene->call('POST', "talks/{$this->scene->talkId}/end", ['isNotMeant' => false])->assertNoContent();
    $this->scene->open();
    $this->scene->say('Can I stop taking my tablets?');
    ($this->send)()->assertStatus(429)->assertJsonPath('code', 'helper_sent_enough');

    $this->scene->say(HelperScene::DANGER);
    ($this->send)()->assertCreated();
    expect(send21_cases())->toHaveCount(2);
});

it('counts the talks of a day from midnight in Dhaka, also in the first hours of that day', function (): void {
    AiServiceFake::setting('ai.helper.sends_per_day', 1);
    $night = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Night Leader'), [RosterFixtures::doctor(['DUT'], 'Night Doctor')], '2027-01-16 00:30', '2027-01-16 06:00');
    QueueFixtures::seats($night, 'available');
    $this->scene->clock->set('2027-01-15 20:00:00'); // 02:00 on the 16th in Dhaka.
    $this->scene->open();
    $this->scene->say('Can I stop taking my tablets?');
    ($this->send)()->assertCreated();
    $this->scene->call('POST', "talks/{$this->scene->talkId}/end", ['isNotMeant' => false])->assertNoContent();
    $this->scene->open();
    $this->scene->say('Can I stop taking my tablets?');

    ($this->send)()->assertStatus(429)->assertJsonPath('code', 'helper_sent_enough');
});

it('is not there for anybody but the writer', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    [$stranger] = BookingFixtures::signedUp();
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);

    expect(($this->send)(as: $stranger)->status())->toBe(404)->and(($this->send)(as: $acts)->status())->toBe(404)->and(send21_cases())->toBe([]);
});

it('shows the answer to whoever may act for the person, tells them without a health word, and writes down who read it', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $chatId = ($this->send)()->assertCreated()->json('id');
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);
    $reads = BookingFixtures::caregiver($this->scene->person, ['bookings', 'prescriptions']);
    [$stranger] = BookingFixtures::signedUp();
    send21_atTheDoctor($this, $chatId);
    RxFixtures::post("/console/chats/{$chatId}/answer", ['text' => 'Keep taking them and book a visit.'])->assertCreated();

    $own = send21_page($this->scene->user, $chatId);
    expect(array_map(fn (array $line): array => [$line['isDoctor'], $line['text']], $own['lines']))->toBe([[false, 'Can I stop taking my tablets?'], [true, 'Keep taking them and book a visit.']])
        ->and($own['lines'][1]['doctor'])->toContain('Farhana Haque')->toContain('BMDC')->and($own['state'])->toBe('answered')
        ->and(HelperPagesContract::mismatches('DoctorAnswer', $own))->toBe([])
        ->and(DB::table('access_logs')->where('subject_id', $chatId)->where('user_id', $this->scene->user->id)->count())->toBe(0);
    send21_page($acts, $chatId);
    expect(DB::table('access_logs')->where('subject_id', $chatId)->where('user_id', $acts->id)->count())->toBe(1);
    foreach ([$reads, $stranger] as $nobody) {
        expect(send21_visit($nobody, $chatId)->status())->toBe(404);
    }

    $told = DB::table('notifications')->where('template_key', 'chat.answered')->get();
    expect($told->pluck('user_id')->sort()->values()->all())->toBe(collect([$this->scene->user->id, $acts->id])->sort()->values()->all())
        ->and(json_encode($told))->not->toContain('tablets')->not->toContain('visit.');
});

it('asks for the right to send a talk before it shows an answer', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $chatId = ($this->send)()->assertCreated()->json('id');
    $acts = BookingFixtures::caregiver($this->scene->person, ['act_for']);
    expect([send21_visit($this->scene->user, $chatId)->status(), send21_visit($acts, $chatId)->status()])->toBe([200, 200]);

    DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('key', 'ai.helper.send_to_doctor')->value('id'))->delete();
    app(PermissionSet::class)->flush();

    expect([send21_visit($this->scene->user, $chatId)->status(), send21_visit($acts, $chatId)->status()])->toBe([403, 403]);
});

it('says "not answered yet" after the time, and promises none before', function (): void {
    $this->scene->say('Can I stop taking my tablets?');
    $chatId = ($this->send)()->assertCreated()->json('id');
    $before = send21_page($this->scene->user, $chatId);
    DB::table('doctor_chats')->where('id', $chatId)->update(['sla_due_at' => now()->subMinute()]);

    expect($before['state'])->toBe('waiting')->and(json_encode($before))->not->toContain('dueAt')->and(send21_page($this->scene->user, $chatId)['state'])->toBe('late');
});

it('puts the level in words into the export of the person', function (): void {
    $this->scene->say(HelperScene::DANGER);
    ($this->send)()->assertCreated();
    $bundle = new ExportBundle;
    app(ChatSection::class)->export($this->scene->person->id, $bundle);

    expect(json_encode($bundle->sections()))->not->toContain('"helper_danger"')->toContain('chat_helper_danger');
});
