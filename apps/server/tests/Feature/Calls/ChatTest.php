<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Events\ConsultMessageCreated;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CallPagesContract;
use Tests\Support\CallScene;
use Tests\Support\DeletionFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 19: the lines written beside a call. They go to our server, are stored sealed, are announced with their id alone,
 * and stand from 30 minutes before the call until the consult is closed.
 */

const CHAT16_LINE = 'The tablet is called Metformin 500';

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->side = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call/messages";
    $this->desk = "/console/consults/{$this->scene->consultId}/call/messages";
});

/** One question or line of this login. */
function chat16(User $user, string $url, ?string $line = null): TestResponse
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, str_starts_with($url, '/console') ? Surface::Console : Surface::PatientWeb);

    return $line === null ? test()->flushHeaders()->getJson($url) : test()->flushHeaders()->postJson($url, ['body' => $line]);
}

function chat16_guest(CallScene $scene, string $name = 'Uncle Kamal'): User
{
    $guest = PeopleFixtures::patient($name)[0];
    CallInvite::factory()->create(['consult_id' => $scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => now(), 'terms_version' => 1, 'invited_by' => $scene->patient->id]);

    return $guest;
}

it('keeps what both sides write, in its order, and says to each who wrote it', function (): void {
    $first = chat16($this->scene->patient, $this->side, '  '.CHAT16_LINE."  \n")->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
    chat16($this->scene->doctorLogin, $this->desk, "How often?\nMorning or night?")->assertCreated();
    $seen = chat16($this->scene->doctorLogin, $this->desk)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect(CallPagesContract::mismatches('CallMessage', $first->json()))->toBe([])->and($first->json('body'))->toBe(CHAT16_LINE)
        ->and(CallPagesContract::mismatches('CallMessages', $seen->json()))->toBe([])
        ->and(array_map(fn (array $one): array => [$one['body'], $one['name'], $one['isMe'], $one['isDoctor']], $seen->json('messages')))->toBe([
            [CHAT16_LINE, 'Rahima Begum', false, false], ["How often?\nMorning or night?", 'Dr. Farhana Haque', true, true],
        ])
        ->and([$seen->json('isOpen'), $seen->json('hasMore')])->toBe([true, false])
        ->and(array_column(chat16($this->scene->patient, $this->side)->json('messages'), 'isMe'))->toBe([true, false]);
});

it('stores a line sealed, and neither the audit log nor the live line holds a word of it', function (): void {
    Event::fake([ConsultMessageCreated::class]);
    $id = chat16($this->scene->patient, $this->side, CHAT16_LINE)->json('id');
    $row = (array) DB::table('call_messages')->sole();

    expect($row['body_enc'])->not->toContain('Metformin')->and(CallMessage::query()->sole()->body_enc)->toBe(CHAT16_LINE)
        ->and($row['id'])->toBe($id)->and($row['sender_user_id'])->toBe($this->scene->patient->id)
        ->and((string) DB::table('audit_logs')->selectRaw("string_agg(row_to_json(audit_logs)::text, ' ') AS line")->value('line'))->toContain('call.message_sent')->not->toContain('Metformin')
        ->and(DB::table('audit_logs')->where('action', 'call.message_sent')->where('subject_id', $id)->count())->toBe(1);
    Event::assertDispatchedTimes(ConsultMessageCreated::class, 1);
    Event::assertDispatched(ConsultMessageCreated::class, fn (ConsultMessageCreated $told): bool => $told->broadcastWith() === ['message' => $id]
        && $told->broadcastAs() === 'consult.message_created' && $told->broadcastOn()->name === "private-consults.{$this->scene->consultId}");
});

it('gives 50 lines at a time, and with "after" what came since', function (): void {
    foreach (range(1, 52) as $number) {
        $this->scene->clock->advance('1 second');
        CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $this->scene->patient->id, 'body_enc' => "Line {$number}",
            'sent_at' => $this->scene->clock->now()]);
    }
    $page = chat16($this->scene->patient, $this->side)->assertOk();
    $rest = chat16($this->scene->patient, $this->side.'?after='.$page->json('messages.49.id'))->assertOk();
    $last = $rest->json('messages.1.id');

    expect($page->json('messages'))->toHaveCount(50)->and($page->json('messages.0.body'))->toBe('Line 1')->and($page->json('hasMore'))->toBeTrue()
        ->and(array_column($rest->json('messages'), 'body'))->toBe(['Line 51', 'Line 52'])->and($rest->json('hasMore'))->toBeFalse()
        ->and(chat16($this->scene->patient, $this->side."?after={$last}")->json('messages'))->toBe([]);
});

it('puts two lines of one moment one behind the other, so none is missed by "after"', function (): void {
    $first = chat16($this->scene->patient, $this->side, 'One')->json('id');
    $second = chat16($this->scene->patient, $this->side, 'Two')->json('id');

    expect(array_column(chat16($this->scene->patient, $this->side."?after={$first}")->json('messages'), 'id'))->toBe([$second]);
});

it('misses no line that has the very same time as the last one', function (): void {
    $ids = array_map(fn (string $line): string => CallMessage::factory()->create(['consult_id' => $this->scene->consultId, 'sender_user_id' => $this->scene->patient->id,
        'body_enc' => $line, 'sent_at' => $this->scene->clock->now()])->id, ['One', 'Two', 'Three']);
    sort($ids);
    $after = fn (string $id): array => array_column(chat16($this->scene->patient, $this->side."?after={$id}")->json('messages'), 'id');

    expect($after($ids[0]))->toBe([$ids[1], $ids[2]])->and($after($ids[1]))->toBe([$ids[2]])->and($after($ids[2]))->toBe([]);
});

it('takes no line of another consult as a place to go on from', function (): void {
    $other = CallMessage::factory()->create(['consult_id' => $this->scene->another()->consultId]);
    $answers = array_map(fn (string $after): array => [($answer = chat16($this->scene->patient, $this->side."?after={$after}"))->getStatusCode(), $answer->json('errors')], [$other->id, (string) Str::uuid7(), 'no-id']);

    expect($answers[0][0])->toBe(422)->and($answers[1])->toBe($answers[0])->and($answers[2][0])->toBe(422);
});

it('is open from 30 minutes before the start until the consult is closed, and can be read after that', function (): void {
    $try = fn (): array => [chat16($this->scene->patient, $this->side)->json('isOpen'), chat16($this->scene->patient, $this->side, 'Hello')->getStatusCode()];
    $this->scene->clock->set('2027-01-15 06:29:59');
    expect($try())->toBe([false, 409])->and(chat16($this->scene->patient, $this->side, 'Hello')->json('code'))->toBe('chat_closed');
    $this->scene->clock->set('2027-01-15 06:30:00');
    expect($try())->toBe([true, 201]);
    $this->scene->talking(15);
    expect($try())->toBe([true, 201]);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'ended', 'ended_at' => $this->scene->clock->now(), 'service_outcome' => 'enough']);
    expect($try())->toBe([true, 201]);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'closed', 'closed_at' => $this->scene->clock->now(), 'checklist_done_at' => $this->scene->clock->now(), 'close_kind' => 'signed', 'closed_by' => $this->scene->doctorLogin->id]);
    expect($try())->toBe([false, 409])->and(chat16($this->scene->patient, $this->side)->json('messages'))->toHaveCount(3);
});

it('opens earlier or later as the office sets it, and not at all for a consult that was called off', function (): void {
    MessageFixtures::setting('calls.chat_before_minutes', 60);
    $this->scene->clock->set('2027-01-15 06:00:00');
    chat16($this->scene->patient, $this->side, 'Hello')->assertCreated();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']);

    chat16($this->scene->patient, $this->side, 'Hello')->assertStatus(409)->assertJsonPath('code', 'chat_closed');
});

it('refuses an empty line and one that is too long, in the words of the page', function (): void {
    MessageFixtures::setting('text.max_chars', ['default' => 2000, 'symptoms' => 1000, 'chat' => 100]);
    foreach (['', " \n\t ", null, ['a']] as $nothing) {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);
        $this->postJson($this->side, ['body' => $nothing])->assertStatus(422)->assertJsonStructure(['errors' => ['body']]);
    }
    chat16($this->scene->patient, $this->side, str_repeat('ক', 101))->assertStatus(422)->assertJsonStructure(['errors' => ['body']]);
    chat16($this->scene->patient, $this->side, str_repeat('ক', 100))->assertCreated();

    expect(DB::table('call_messages')->count())->toBe(1);
});

it('lets a guest write and read in their one call, and tells them no id of the person', function (): void {
    $guest = chat16_guest($this->scene);
    chat16($this->scene->patient, $this->side, 'Hello uncle')->assertCreated();
    chat16($guest, "/app/calls/{$this->scene->consultId}/call/messages", 'I am here')->assertCreated();
    $seen = chat16($guest, "/app/calls/{$this->scene->consultId}/call/messages")->assertOk();

    expect(array_column($seen->json('messages'), 'name'))->toBe(['Rahima Begum', 'Uncle Kamal'])
        ->and((string) $seen->getContent())->not->toContain($this->scene->person->id)->not->toContain($this->scene->bookingId)->not->toContain($this->scene->patient->id);
});

it('shows the lines to no doctor and no guest once the account of the patient is switched off or gone', function (string $how): void {
    $guest = chat16_guest($this->scene);
    $theirs = "/app/calls/{$this->scene->consultId}/call/messages";
    chat16($this->scene->patient, $this->side, CHAT16_LINE)->assertCreated();
    expect(chat16($this->scene->doctorLogin, $this->desk)->json('messages'))->toHaveCount(1)->and(chat16($guest, $theirs)->json('messages'))->toHaveCount(1);
    $how === 'off' ? DeletionFixtures::off($this->scene->person) : DB::table('persons')->where('id', $this->scene->person->id)->update(['deleted_at' => now()]);

    expect(chat16($this->scene->doctorLogin, $this->desk)->assertOk()->json())->toBe(['messages' => [], 'isOpen' => false, 'hasMore' => false, 'takenOver' => null])
        ->and(chat16($guest, $theirs)->assertOk()->json('messages'))->toBe([])
        ->and(chat16($this->scene->doctorLogin, $this->desk, 'Hello?')->assertStatus(409)->json('code'))->toBe('chat_closed');
})->with(['switched off' => 'off', 'removed' => 'removed']);

it('shows a guest only what was written since their own yes, also when they ask for what came after an older line', function (): void {
    $old = chat16($this->scene->patient, $this->side, CHAT16_LINE)->assertCreated()->json('id');
    $this->scene->clock->advance('1 minute');
    $guest = chat16_guest($this->scene);
    $url = "/app/calls/{$this->scene->consultId}/call/messages";
    expect(chat16($guest, $url)->assertOk()->json('messages'))->toBe([]);
    $this->scene->clock->advance('1 minute');
    chat16($this->scene->patient, $this->side, 'Hello uncle')->assertCreated();

    expect(array_column(chat16($guest, $url)->json('messages'), 'body'))->toBe(['Hello uncle'])
        // An older line is as unknown to them as one that does not exist.
        ->and(chat16($guest, $url."?after={$old}")->assertStatus(422)->json('errors'))->toBe(chat16($guest, $url.'?after='.Str::uuid7())->json('errors'))
        ->and(chat16($this->scene->patient, $this->side)->json('messages'))->toHaveCount(2);
});

it('shuts the lines for a guest with the consult, while the patient and the doctor still read them', function (string $end): void {
    $guest = chat16_guest($this->scene);
    $url = "/app/calls/{$this->scene->consultId}/call/messages";
    $consult = DB::table('consults')->where('id', $this->scene->consultId);
    chat16($guest, $url, 'I am here')->assertCreated();
    if ($end === 'closed') {
        $this->scene->talking(15);
        $now = $this->scene->clock->now();
        $consult->clone()->update(['status' => 'ended', 'ended_at' => $now, 'service_outcome' => 'enough']);
        expect(chat16($guest, $url)->json('messages'))->toHaveCount(1);
        $consult->clone()->update(['status' => 'closed', 'closed_at' => $now, 'checklist_done_at' => $now, 'close_kind' => 'signed', 'closed_by' => $this->scene->doctorLogin->id]);
    } else {
        $consult->clone()->update(['status' => 'cancelled']);
    }

    expect(chat16($guest, $url)->assertOk()->json())->toBe(['messages' => [], 'isOpen' => false, 'hasMore' => false, 'takenOver' => null])
        ->and(chat16($guest, $url, 'Hello?')->assertStatus(409)->json('code'))->toBe('chat_closed')
        ->and(chat16($this->scene->patient, $this->side)->json('messages'))->toHaveCount(1)
        ->and(chat16($this->scene->doctorLogin, $this->desk)->json('messages'))->toHaveCount(1);
})->with(['closed', 'cancelled']);

it('lets a guest read for 60 minutes after the end, also when nobody closes the consult', function (): void {
    $guest = chat16_guest($this->scene);
    $url = "/app/calls/{$this->scene->consultId}/call/messages";
    $this->scene->talking(15);
    chat16($guest, $url, 'I am here')->assertCreated();
    $end = $this->scene->clock->now();
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'ended', 'ended_at' => $end, 'service_outcome' => 'enough']);
    $this->scene->clock->set($end->addMinutes(59));
    expect(chat16($guest, $url)->json('messages'))->toHaveCount(1);
    $this->scene->clock->set($end->addMinutes(61));
    expect(chat16($guest, $url)->assertOk()->json())->toBe(['messages' => [], 'isOpen' => false, 'hasMore' => false, 'takenOver' => null]);
    chat16($guest, $url, 'Hello?')->assertStatus(409)->assertJsonPath('code', 'chat_closed');
    expect(chat16($this->scene->patient, $this->side)->json('messages'))->toHaveCount(1);
    MessageFixtures::setting('calls.guest_read_after_minutes', 90);

    expect(chat16($guest, $url)->json('messages'))->toHaveCount(1);
});

it('knows a guest no more whose invitation was taken back', function (): void {
    $guest = chat16_guest($this->scene);
    $url = "/app/calls/{$this->scene->consultId}/call/messages";
    chat16($guest, $url, 'I am here')->assertCreated();
    DB::table('call_invites')->where('invited_user_id', $guest->id)->update(['revoked_at' => $this->scene->clock->now()]);

    chat16($guest, $url)->assertNotFound();
    chat16($guest, $url, 'Hello?')->assertNotFound();
});

it('writes down that a doctor read the lines, once in 15 minutes, and "after" keeps no reading out', function (): void {
    $line = chat16($this->scene->patient, $this->side, CHAT16_LINE)->json('id');
    $read = [$this->scene->person->id, 'consult', 'DOC', $this->scene->consultId];
    $reads = fn (): array => OfficeFixtures::reads($this->scene->doctorLogin);
    chat16($this->scene->doctorLogin, $this->desk."?after={$line}")->assertOk();
    expect($reads())->toBe([$read]);
    $this->scene->clock->advance('14 minutes');
    chat16($this->scene->doctorLogin, $this->desk)->assertOk();
    expect($reads())->toBe([$read]);
    $this->scene->clock->advance('2 minutes');
    chat16($this->scene->doctorLogin, $this->desk)->assertOk();

    expect($reads())->toBe([$read, $read])
        // The own side reads its own: nobody is told about it.
        ->and(DB::table('access_logs')->where('subject_id', $this->scene->consultId)->where('user_id', $this->scene->patient->id)->count())->toBe(0);
});

it('shows the next doctor nothing of it before the patient has said yes to them', function (): void {
    chat16($this->scene->patient, $this->side, CHAT16_LINE)->assertCreated();
    $next = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    $login = RosterFixtures::login($next);
    $this->scene->passTo($next);
    expect(chat16($login, $this->desk)->assertOk()->json())->toBe(['messages' => [], 'isOpen' => false, 'hasMore' => false, 'takenOver' => null])
        // Nothing was shown, so nothing was read.
        ->and(OfficeFixtures::reads($login))->toBe([]);
    chat16($login, $this->desk, 'Hello')->assertStatus(409)->assertJsonPath('code', 'chat_closed');

    app(GiveBookingConsent::class)->handle($this->scene->patient, $this->scene->person->id, $this->scene->bookingId, 1, 'en');
    expect(chat16($login, $this->desk)->json('messages.0.body'))->toBe(CHAT16_LINE);
});

it('asks for the key of the chat at each address, and counts the lines', function (): void {
    foreach (['app.people.consults.call.', 'app.calls.', 'console.consults.call.'] as $base) {
        foreach (['messages.index' => 'throttle:api', 'messages.store' => 'throttle:call_write'] as $end => $limiter) {
            expect(Route::getRoutes()->getByName($base.$end)?->gatherMiddleware())->toContain('can:calls.chat.use')->toContain($limiter);
        }
    }
});
