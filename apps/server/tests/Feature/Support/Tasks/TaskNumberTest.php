<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Core\Phone\BdPhone;
use App\Modules\Support\Actions\Chat\WriteMessage;
use App\Modules\Support\Actions\Tasks\OpenSupportTask;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\ContactMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\SupportFixtures;

/*
 * The work list shows a masked number; the whole one comes from one call that is written down (plan-WP-15 decision 23), also where the
 * task names no person: a login only, or somebody from the contact page.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->office = SupportFixtures::staff();
    $this->open = fn (TaskKind $kind, string $type, ?string $person = null, ?string $login = null, ?string $id = null): string => app(OpenSupportTask::class)
        ->for($kind, new MessageAbout($type, $id ?? (string) Str::uuid7()), $person, $this->clock->now(), $login);
});

/** @return array<string, mixed> the row of the list */
function wp15bTaskRow(string $task): array
{
    return SupportFixtures::page(test()->office, "/admin/support/tasks?filter[task]={$task}")['list']['data'][0];
}

it('masks the number on the list and shows it whole after one call, with its lines', function (string $who): void {
    [$task, $phone, $person] = match ($who) {
        'a person' => (function (): array {
            $user = SupportFixtures::patient();
            $person = (string) DB::table('persons')->where('user_id', $user->id)->value('id');

            return [($this->open)(TaskKind::CareCall, 'intervention', $person), (string) $user->phone_enc, $person];
        })->call($this),
        'a login without a person' => (function (): array {
            $user = FlowsFixtures::login(['OPS'], phone: '+8801711000071');

            return [($this->open)(TaskKind::CallBack, 'support_thread', null, $user->id), '+8801711000071', null];
        })->call($this),
        'the contact page' => (function (): array {
            $message = ContactMessage::factory()->create();

            return [($this->open)(TaskKind::CallBack, 'contact_message', null, null, $message->id), (string) $message->phone_enc, null];
        })->call($this),
    };

    $row = wp15bTaskRow($task);
    expect($row['phone'])->toBe(BdPhone::mask($phone))->and(json_encode($row))->not->toContain(substr($phone, -8))
        ->and(DB::table('audit_logs')->where('action', 'support.number_shown')->count())->toBe(0);
    $reads = fn (): int => DB::table('access_logs')->where('subject_type', 'support_tasks')->where('subject_id', $task)->where('person_id', $person)->count();
    $before = $person === null ? 0 : $reads();

    SupportFixtures::post($this->office, "/admin/support/tasks/{$task}/number")->assertOk()->assertExactJson(['phone' => $phone]);
    $line = DB::table('audit_logs')->where('action', 'support.number_shown')->where('subject_id', $task)->sole();
    expect($line->actor_user_id)->toBe($this->office->id)->and(implode(' ', array_filter((array) $line, is_scalar(...))))->not->toContain(substr($phone, -8));
    if ($person !== null) {
        expect($reads())->toBe($before + 1);
    }
})->with(['a person', 'a login without a person', 'the contact page']);

it('gives no number of a task that has ended, of a danger message, or of a login that its owner has frozen, and writes no line', function (): void {
    $user = SupportFixtures::patient();
    $person = (string) DB::table('persons')->where('user_id', $user->id)->value('id');
    $ended = ($this->open)(TaskKind::CareCall, 'intervention', $person);
    SupportFixtures::post($this->office, "/admin/support/tasks/{$ended}/outcome", ['reached' => true, 'note' => 'Fine'])->assertSessionHasNoErrors();
    $danger = ($this->open)(TaskKind::DangerMessage, 'support_thread', $person, $user->id);

    // Frozen because somebody else took the number over: the one that stands there is theirs.
    $frozen = ($this->open)(TaskKind::LockedOut, 'login', $person, $user->id);
    expect(wp15bTaskRow($frozen)['phone'])->toBeNull();

    foreach ([$ended, $danger, $frozen] as $task) {
        SupportFixtures::post($this->office, "/admin/support/tasks/{$task}/number")->assertOk()->assertExactJson(['phone' => null]);
    }
    expect(DB::table('audit_logs')->where('action', 'support.number_shown')->count())->toBe(0);
});

it('shows no more whole numbers in an hour than the limit says, chats and tasks together', function (): void {
    MessageFixtures::setting('rate_limits.support_number', [2, 60]);
    $user = SupportFixtures::patient();
    app(WriteMessage::class)->handle($user, 'Please call me');
    $task = ($this->open)(TaskKind::CallBack, 'support_thread', null, $user->id);
    $thread = SupportFixtures::chatOf($user)->id;

    SupportFixtures::post($this->office, "/admin/support/tasks/{$task}/number")->assertOk();
    SupportFixtures::post($this->office, "/admin/support/threads/{$thread}/number")->assertOk();
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task}/number")->assertTooManyRequests();
    SupportFixtures::post($this->office, "/admin/support/threads/{$thread}/number")->assertTooManyRequests();
    expect(DB::table('audit_logs')->where('action', 'support.number_shown')->count())->toBe(2);

    // Each of our people has a count of their own.
    SupportFixtures::post(SupportFixtures::staff(name: 'Other Office'), "/admin/support/tasks/{$task}/number")->assertOk();
});

it('is closed to everybody without the right', function (): void {
    $task = ($this->open)(TaskKind::LockedOut, 'login', null, SupportFixtures::patient()->id);

    foreach ([['FIN'], ['CE'], ['ML']] as $roles) {
        SupportFixtures::post(SupportFixtures::staff($roles), "/admin/support/tasks/{$task}/number")->assertForbidden();
    }
    SupportFixtures::post($this->office, '/admin/support/tasks/0191b1c0-0000-7000-8000-000000000001/number')->assertNotFound();
});
