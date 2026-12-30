<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Support\Actions\Tasks\OpenSupportTask;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Support\OwnSide;
use Illuminate\Support\Facades\DB;
use Tests\Support\PeopleFixtures;
use Tests\Support\SupportFixtures;

/*
 * Nobody of the office reads or answers a conversation of their own side: a conversation can say "I am pregnant" exactly like a
 * prescription. One exception, because a life goes before privacy: a danger word nobody has seen yet may be opened by anybody on duty.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    [$this->writer, $this->writerPerson] = PeopleFixtures::patient();
    $this->office = SupportFixtures::staff();
});

/** The staff login and this patient login are one human: the same number on both. */
function wp15bSameNumber(User $staff, User $patient): void
{
    DB::update('UPDATE users SET (phone_enc, phone_hash) = (SELECT p.phone_enc, p.phone_hash FROM users p WHERE p.id = ?) WHERE id = ?', [$patient->id, $staff->id]);
    $staff->refresh();
}

/** The patient login of somebody of the office, and its person. @return array{0: User, 1: Person} */
function wp15bOfficeAtHome(): array
{
    [$home, $person] = PeopleFixtures::patient('Nadia at home');
    wp15bSameNumber(test()->office, $home);

    return [$home, $person];
}

function wp15bLoginOf(Person $person): User
{
    return User::query()->findOrFail($person->user_id);
}

/** A chat of the writer; the address of its page for the office. */
function wp15bChatUrl(string $words = 'I am pregnant and nobody knows', string $kind = 'chat'): string
{
    $kind === 'chat'
        ? SupportFixtures::post(test()->writer, '/app/support/messages', ['body' => $words])->assertSessionHasNoErrors()
        : SupportFixtures::post(test()->writer, '/app/support/call-backs', ['at' => '2027-01-16T04:00:00Z', 'note' => $words])->assertSessionHasNoErrors();

    return '/admin/support/threads/'.SupportFixtures::chatOf(test()->writer, $kind)->id;
}

/** @return int the refusals in the audit log */
function wp15bRefusals(): int
{
    return DB::table('audit_logs')->where('action', OwnSide::REFUSED)->where('actor_user_id', test()->office->id)->count();
}

$sides = [
    'it is their own, with another login' => [fn () => wp15bSameNumber($this->office, $this->writer)],
    'husband and wife in one family' => [function (): void {
        PeopleFixtures::adult(PeopleFixtures::group($this->writerPerson), wp15bOfficeAtHome()[1], manages: false);
    }],
    'their grown child' => [function (): void {
        PeopleFixtures::adult(PeopleFixtures::group(wp15bOfficeAtHome()[1]), $this->writerPerson, manages: false);
    }],
    'somebody who shares records with them' => [function (): void {
        [$home, $person] = wp15bOfficeAtHome();
        PeopleFixtures::adult(PeopleFixtures::group($this->writerPerson), $person, manages: false);
        PeopleFixtures::share($this->writerPerson, $home, ['bookings']);
    }],
];

it('refuses every door of a conversation of the own side, and a colleague goes on with it', function (Closure $tie): void {
    $url = wp15bChatUrl();
    $tie->call($this);

    // The page leads back to the list, with the reason.
    SupportFixtures::get($this->office, $url)->assertRedirect('/admin/support');
    foreach (['take' => [], 'messages' => ['body' => 'We help you'], 'close' => []] as $door => $data) {
        SupportFixtures::post($this->office, "{$url}/{$door}", $data)->assertSessionHasErrors();
    }
    SupportFixtures::in($this->office);
    $this->postJson("{$url}/number")->assertStatus(409)->assertJson(['code' => 'colleague_does'])->assertJsonMissingPath('phone');

    $chat = SupportFixtures::chatOf($this->writer);
    expect([$chat->status, $chat->assigned_to])->toBe(['open', null])
        ->and(SupportMessage::query()->where('sender_side', 'staff')->count())->toBe(0)
        // Each refusal has its line, and no line holds a word of the conversation.
        ->and(wp15bRefusals())->toBe(5)
        ->and(DB::table('audit_logs')->where('action', OwnSide::REFUSED)->get(['before', 'after', 'reason'])->toJson())->not->toContain('pregnant')
        ->and(DB::table('access_logs')->where('subject_type', 'support_threads')->count())->toBe(0);

    $colleague = SupportFixtures::staff(['OPS'], 'Selim Office');
    expect(SupportFixtures::page($colleague, $url)['thread']['isOwnSide'])->toBeFalse();
    SupportFixtures::post($colleague, "{$url}/messages", ['body' => 'We help you'])->assertSessionHasNoErrors();
    expect(SupportFixtures::chatOf($this->writer)->status)->toBe('waiting_user');
})->with($sides);

it('keeps the row in the list, without a link', function (Closure $tie): void {
    wp15bChatUrl();
    $other = SupportFixtures::patient('Karim Mia');
    SupportFixtures::post($other, '/app/support/messages', ['body' => 'Hello']);
    $tie->call($this);

    $rows = collect(SupportFixtures::page($this->office, '/admin/support')['list']['data'])->keyBy('name');
    expect($rows)->toHaveCount(2)
        ->and($rows['Rahima Begum']['url'])->toBeNull()
        ->and($rows['Karim Mia']['url'])->toBe('/admin/support/threads/'.SupportFixtures::chatOf($other)->id);
})->with($sides);

it('refuses the task of a call-back of the own side, and shows no number, no words and no link', function (Closure $tie): void {
    wp15bChatUrl('About my pregnancy', 'call_back');
    $tie->call($this);
    $task = SupportFixtures::task('call_back');
    $colleague = SupportFixtures::staff(['OPS'], 'Selim Office');

    $row = SupportFixtures::page($this->office, '/admin/support/tasks')['list']['data'][0];
    expect([$row['name'], $row['phone'], $row['note'], $row['caseUrl'], $row['isOwnSide']])->toBe(['Rahima Begum', null, null, null, true]);

    $url = "/admin/support/tasks/{$task->id}";
    SupportFixtures::post($this->office, "{$url}/take")->assertSessionHasErrors();
    SupportFixtures::post($this->office, "{$url}/outcome", ['reached' => true, 'note' => 'Reached'])->assertSessionHasErrors();
    SupportFixtures::in($this->office);
    $this->postJson("{$url}/number")->assertStatus(409)->assertJson(['code' => 'colleague_does']);
    expect([$task->refresh()->status, $task->assigned_to, $task->outcome_note_enc])->toBe(['open', null, null])->and(wp15bRefusals())->toBe(3);

    expect(SupportFixtures::page($colleague, '/admin/support/tasks')['list']['data'][0]['isOwnSide'])->toBeFalse();
    SupportFixtures::post($colleague, "{$url}/take")->assertSessionHasNoErrors();
    expect($task->refresh()->assigned_to)->toBe($colleague->id);
})->with($sides);

it('lets somebody call their own side when nobody else active holds the right, with a line of its own, and keeps the conversation closed', function (Closure $tie): void {
    $chat = wp15bChatUrl('About my pregnancy', 'call_back');
    $tie->call($this);
    $task = SupportFixtures::task('call_back');
    $url = "/admin/support/tasks/{$task->id}";
    $lines = fn (): int => DB::table('audit_logs')->where('action', OwnSide::CALLED_ALONE)->where('actor_user_id', $this->office->id)->where('subject_id', $task->id)->count();
    // Neither a colleague who has left nor one without the right for these calls can do it.
    $leaves = fn (User $one): int => DB::table('users')->where('id', $one->id)->update(['status' => 'locked']);
    $leaves(SupportFixtures::staff(['OPS'], 'Gone Office'));
    SupportFixtures::staff(['FIN'], 'Fahim Finance');

    // The number, but neither the words nor the way to the conversation.
    $row = SupportFixtures::page($this->office, '/admin/support/tasks')['list']['data'][0];
    expect([$row['isOwnSide'], $row['isNobodyElse'], $row['caseUrl'], $row['note']])->toBe([true, true, null, null])->and($row['phone'])->toBeString();

    SupportFixtures::post($this->office, "{$url}/number")->assertOk()->assertJson(['phone' => (string) $this->writer->phone_enc]);
    SupportFixtures::post($this->office, "{$url}/take")->assertSessionHasNoErrors();
    expect($lines())->toBe(2)->and($task->refresh()->assigned_to)->toBe($this->office->id);
    SupportFixtures::get($this->office, $chat)->assertRedirect('/admin/support');
    foreach (['take' => [], 'messages' => ['body' => 'I call you'], 'close' => []] as $door => $data) {
        SupportFixtures::post($this->office, "{$chat}/{$door}", $data)->assertSessionHasErrors();
    }

    // Somebody with the right is there again: from this moment a colleague does it.
    $colleague = SupportFixtures::staff(['OPS'], 'Selim Office');
    SupportFixtures::post($this->office, "{$url}/outcome", ['reached' => true, 'note' => 'Reached'])->assertSessionHasErrors();
    expect(SupportFixtures::page($this->office, '/admin/support/tasks')['list']['data'][0])->toMatchArray(['isOwnSide' => true, 'isNobodyElse' => false, 'phone' => null]);

    $leaves($colleague);
    SupportFixtures::post($this->office, "{$url}/outcome", ['reached' => true, 'note' => 'Reached'])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('done')->and($lines())->toBe(3);
})->with($sides);

it('lets two of the office who are both near the person call when nobody else is there, and neither as soon as somebody else is', function (): void {
    $chat = wp15bChatUrl('About my pregnancy', 'call_back');
    wp15bSameNumber($this->office, $this->writer);
    $group = PeopleFixtures::group($this->writerPerson);
    $second = SupportFixtures::staff(['OPS'], 'Selim Office');
    [$home, $person] = PeopleFixtures::patient('Selim at home');
    wp15bSameNumber($second, $home);
    PeopleFixtures::adult($group, $person, manages: false);
    $task = SupportFixtures::task('call_back');
    $url = "/admin/support/tasks/{$task->id}";
    $rows = fn (User $one): array => array_intersect_key(SupportFixtures::page($one, '/admin/support/tasks')['list']['data'][0], ['isOwnSide' => 1, 'isNobodyElse' => 1, 'caseUrl' => 1]);
    $lines = fn (User $one): int => DB::table('audit_logs')->where('action', OwnSide::CALLED_ALONE)->where('actor_user_id', $one->id)->where('subject_id', $task->id)->count();

    foreach ([$this->office, $second] as $one) {
        expect($rows($one))->toBe(['caseUrl' => null, 'isOwnSide' => true, 'isNobodyElse' => true]);
        SupportFixtures::post($one, "{$url}/number")->assertOk()->assertJson(['phone' => (string) $this->writer->phone_enc]);
        expect($lines($one))->toBe(1);
        // The conversation stays closed to both.
        SupportFixtures::get($one, $chat)->assertRedirect('/admin/support');
        SupportFixtures::post($one, "{$chat}/messages", ['body' => 'I call you'])->assertSessionHasErrors();
    }

    // One who is not near the person: from this moment neither of the two.
    SupportFixtures::staff(['OPS'], 'Tania Office');
    foreach ([$this->office, $second] as $one) {
        expect($rows($one))->toBe(['caseUrl' => null, 'isOwnSide' => true, 'isNobodyElse' => false]);
        SupportFixtures::post($one, "{$url}/number")->assertSessionHasErrors();
        SupportFixtures::post($one, "{$url}/take")->assertSessionHasErrors();
        expect($lines($one))->toBe(1);
    }
    expect($task->refresh()->assigned_to)->toBeNull();
});

it('asks for each person of the list whether somebody else is there: a colleague can be near one and not near the other', function (): void {
    [, $home] = wp15bOfficeAtHome();
    $second = SupportFixtures::staff(['OPS'], 'Selim Office');
    wp15bSameNumber($second, $this->writer);
    PeopleFixtures::adult(PeopleFixtures::group($home), $this->writerPerson, manages: false);
    [$child, $childPerson] = PeopleFixtures::patient('Grown child');
    PeopleFixtures::share($childPerson, wp15bLoginOf($home), ['bookings']);
    wp15bChatUrl('A call', 'call_back');
    SupportFixtures::post($child, '/app/support/call-backs', ['at' => '2027-01-16T05:00:00Z', 'note' => 'A call'])->assertSessionHasNoErrors();

    $rows = SupportFixtures::page($this->office, '/admin/support/tasks')['list']['data'];
    expect(array_column($rows, 'isOwnSide'))->toBe([true, true])->and(array_column($rows, 'isNobodyElse'))->toBe([true, false]);
});

it('leaves every other kind of call to whoever is there: it says only "please call"', function (): void {
    wp15bSameNumber($this->office, $this->writer);
    $task = app(OpenSupportTask::class)->for(TaskKind::CriticalAlert, new MessageAbout('intervention', '0191b1c0-0000-7000-8000-000000000001'), $this->writerPerson->id, $this->clock->now());

    SupportFixtures::post($this->office, "/admin/support/tasks/{$task}/take")->assertSessionHasNoErrors();
    expect(wp15bRefusals())->toBe(0);
});

it('opens an unseen danger word to anybody on duty, own side or not, until it was seen', function (Closure $tie): void {
    $url = wp15bChatUrl(SupportFixtures::DANGER);
    $tie->call($this);

    expect(SupportFixtures::page($this->office, '/admin/support')['urgent'][0]['url'])->toBe($url);
    $page = SupportFixtures::page($this->office, $url)['thread'];
    expect([$page['lines'][0]['body'], $page['isOwnSide']])->toBe([SupportFixtures::DANGER, true])
        // A word of its own for this opening, next to the line that every opening leaves.
        ->and(DB::table('audit_logs')->where('action', OwnSide::DANGER_OPENED)->where('actor_user_id', $this->office->id)->count())->toBe(1)
        ->and(DB::table('access_logs')->where('subject_type', 'support_threads')->where('user_id', $this->office->id)->count())->toBe(1);

    // To call them, that is what it was opened for. To answer and to end it is still the work of a colleague.
    SupportFixtures::post($this->office, "{$url}/number")->assertOk()->assertJson(['phone' => (string) $this->writer->phone_enc]);
    SupportFixtures::post($this->office, "{$url}/messages", ['body' => 'I come', 'urgent_at' => $page['urgentAt']])->assertSessionHasErrors();
    SupportFixtures::post($this->office, "{$url}/take")->assertSessionHasErrors();
    expect(SupportFixtures::chatOf($this->writer)->urgent_seen_at)->toBeNull();

    // "I have seen it" leads to the list, for the page is closed to them again.
    SupportFixtures::post($this->office, "{$url}/seen", ['urgent_at' => $page['urgentAt']])->assertSessionHasNoErrors()->assertRedirect('/admin/support');
    expect(SupportFixtures::chatOf($this->writer)->urgent_seen_by)->toBe($this->office->id);
    SupportFixtures::get($this->office, $url)->assertRedirect('/admin/support');
    SupportFixtures::in($this->office);
    $this->postJson("{$url}/number")->assertStatus(409)->assertJson(['code' => 'colleague_does']);
})->with($sides);

it('asks once for a whole page of the list', function (): void {
    [, $home] = wp15bOfficeAtHome();
    $group = PeopleFixtures::group($home);
    $count = function (): int {
        SupportFixtures::in($this->office);
        DB::flushQueryLog();
        DB::enableQueryLog();
        SupportFixtures::get($this->office, '/admin/support')->assertOk();

        return count(DB::getQueryLog());
    };
    wp15bChatUrl();
    PeopleFixtures::adult($group, $this->writerPerson, manages: false);
    $one = $count();
    foreach (['A', 'B', 'C', 'D'] as $name) {
        [$user, $person] = PeopleFixtures::patient($name);
        PeopleFixtures::adult($group, $person, manages: false);
        SupportFixtures::post($user, '/app/support/messages', ['body' => 'Hello']);
    }

    expect($count())->toBeLessThanOrEqual($one);
});
