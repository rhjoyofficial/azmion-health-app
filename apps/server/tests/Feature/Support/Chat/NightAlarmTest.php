<?php

declare(strict_types=1);

use App\Core\Settings\Checks\AlarmPhones;
use App\Modules\Support\Jobs\AlarmClockJob;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Support\DangerWords;
use Illuminate\Support\Facades\DB;
use Tests\Support\MessageFixtures;
use Tests\Support\SupportFixtures;

/*
 * Danger words and who is woken by them (plan-WP-15 decisions 22 and 34; threats T15 and T16). It is one in the morning in Dhaka.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot('2027-01-15 19:00:00');
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
});

function wp15bWrites(string $words): void
{
    SupportFixtures::post(test()->patient, '/app/support/messages', ['body' => $words])->assertSessionHasNoErrors();
}

/** The clock of every minute, for so many minutes. */
function wp15bMinutes(int $minutes): void
{
    for ($minute = 0; $minute < $minutes; $minute++) {
        test()->clock->advance('1 minute');
        AlarmClockJob::dispatchSync();
    }
}

it('finds the phrases of the published list in both languages and any spelling, and nothing else', function (string $words, bool $isDanger): void {
    expect(app(DangerWords::class)->in($words))->toBe($isDanger);
})->with([
    'as in the list' => ['chest pain', true],
    'capitals, two spaces, a comma' => ['He has CHEST,  Pain!', true],
    'more letters after it' => ['chest pains since noon', true],
    'a line between' => ["chest\npain", true],
    'curly apostrophe' => ['I can’t breathe', true],
    'no apostrophe' => ['i cant breathe', true],
    'Bangla' => ['আমার বুকে ব্যথা', true],
    'Bangla with an ending' => ['বাবা শ্বাস নিতে পারছেন না', true],
    'Bangla with a joiner nobody sees' => ["বুকে ব্\u{200D}যথা", true],
    'in the middle of another word' => ['the orchest pain', false],
    'something else' => ['I cannot find my receipt', false],
    'nothing' => ['', false],
    // A sign that cannot be read is a blank: better one alarm too many.
    'broken letters' => ["chest \xFF pain", true],
]);

it('compares nothing while no list is published', function (): void {
    DB::table('rule_sets')->where('kind', 'danger_signs')->where('status', 'active')->update(['status' => 'retired']);
    app()->forgetInstance(DangerWords::class);

    expect(app(DangerWords::class)->in('chest pain'))->toBeFalse()->and(app(DangerWords::class)->isListed())->toBeFalse();
    wp15bWrites('chest pain');
    expect(SupportFixtures::chatOf($this->patient)->urgent_at)->toBeNull();
});

it('takes the message, shows the red block in the same answer, puts it on top and wakes each phone once', function (): void {
    SupportFixtures::wakes(5);
    $other = SupportFixtures::patient('Karim Mia');
    SupportFixtures::post($other, '/app/support/messages', ['body' => 'Good night']);
    $this->clock->advance('1 minute');
    wp15bWrites(SupportFixtures::DANGER);

    $page = SupportFixtures::page($this->patient, '/app/support');
    $inbox = SupportFixtures::page($this->office, '/admin/support');
    $sent = DB::table('message_logs')->where('template_key', 'staff.danger_words')->get();
    expect($page['isDanger'])->toBeTrue()
        ->and($page['help']['number'])->toBe('999')
        ->and($page['chat']['lines'])->toHaveCount(1)
        ->and(array_column($inbox['urgent'], 'name'))->toBe(['Rahima Begum'])
        ->and($sent)->toHaveCount(5)
        ->and($sent->pluck('pot')->unique()->all())->toBe(['night_alarm'])
        ->and($sent->pluck('to_masked')->unique())->toHaveCount(5);
    // Never a word of it, nor a name.
    foreach ($sent->pluck('body_enc') as $body) {
        expect(decrypt((string) $body, false))->not->toContain('Rahima')->not->toContain('CHEST')->toContain('1');
    }
});

it('says on the page before the first letter that we are no emergency service, and never that somebody was told', function (): void {
    $page = SupportFixtures::page($this->patient, '/app/support');
    expect([$page['hours'], $page['isOpen'], $page['isDanger']])->toBe([['from' => '09:00', 'to' => '21:00'], false, false])
        // The number the catalogue comes with is a sample, and nobody may call it.
        ->and($page['phone'])->toBeNull();
    MessageFixtures::setting('brand.support_phone', '09612-345678');
    expect(SupportFixtures::page($this->patient, '/app/support')['phone'])->toBe('09612-345678');
});

it('rings one round in ten minutes for the whole house, and what comes between is counted in the next', function (): void {
    SupportFixtures::wakes(2);
    wp15bWrites('chest pain');
    foreach (range(1, 5) as $one) {
        $this->clock->advance('1 second');
        SupportFixtures::post(SupportFixtures::patient("Person {$one}"), '/app/support/messages', ['body' => 'chest pain']);
    }
    $rounds = fn (): int => intdiv(DB::table('message_logs')->where('template_key', 'staff.danger_words')->count(), 2);
    expect($rounds())->toBe(1);
    wp15bMinutes(9);
    expect($rounds())->toBe(1);
    wp15bMinutes(1);
    expect($rounds())->toBe(2)
        ->and(decrypt((string) DB::table('message_logs')->where('template_key', 'staff.danger_words')->orderByDesc('created_at')->orderByDesc('id')->value('body_enc'), false))->toContain('6');
});

it('rings once more after a quarter of an hour, then it is a task for the morning, and a late one is told to the admins', function (): void {
    SupportFixtures::wakes(1);
    $admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    wp15bWrites('chest pain');
    $rounds = fn (): int => DB::table('message_logs')->where('template_key', 'staff.danger_words')->count();
    wp15bMinutes(14);
    expect([$rounds(), SupportTask::query()->count()])->toBe([1, 0]);
    wp15bMinutes(1);
    $task = SupportFixtures::task('danger_message');
    expect($rounds())->toBe(2)
        // Two in the morning: due when we open.
        ->and($task->due_at->toIso8601ZuluString())->toBe('2027-01-16T03:00:00Z');
    wp15bMinutes(30);
    expect($rounds())->toBe(2)->and(SupportTask::query()->count())->toBe(1)
        ->and(DB::table('notifications')->where('template_key', 'staff.task_late')->count())->toBe(0);

    $this->clock->set('2027-01-16 03:01:00');
    AlarmClockJob::dispatchSync();
    AlarmClockJob::dispatchSync();
    expect(DB::table('notifications')->where('template_key', 'staff.task_late')->pluck('user_id')->all())->toBe([$admin->id]);

    // Read in the conversation: the task ends with it.
    $row = SupportFixtures::page($this->office, '/admin/support/tasks')['list']['data'][0];
    expect([$row['name'], $row['phone'], $row['caseUrl']])->toBe([null, null, '/admin/support/threads/'.SupportFixtures::chatOf($this->patient)->id]);
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => true, 'note' => 'fine'])->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, $row['caseUrl'].'/seen', ['urgent_at' => SupportFixtures::shown($this->office, SupportFixtures::chatOf($this->patient))])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('done')->and(SupportFixtures::chatOf($this->patient)->urgent_seen_by)->toBe($this->office->id);
});

it('is due in a quarter of an hour by day', function (): void {
    $this->clock->set('2027-01-15 06:00:00');
    wp15bWrites('chest pain');
    wp15bMinutes(15);
    expect(SupportFixtures::task('danger_message')->due_at->toIso8601ZuluString())->toBe('2027-01-15T06:30:00Z');
});

it('begins again with a second danger word after "seen", also when the task has ended', function (): void {
    SupportFixtures::wakes(1);
    wp15bWrites('chest pain');
    wp15bMinutes(15);
    $chat = SupportFixtures::chatOf($this->patient);
    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/seen", ['urgent_at' => SupportFixtures::shown($this->office, $chat)]);
    expect($chat->refresh()->urgent_seen_at)->not->toBeNull();
    $rung = DB::table('message_logs')->where('template_key', 'staff.danger_words')->count();
    wp15bMinutes(30);
    expect(DB::table('message_logs')->where('template_key', 'staff.danger_words')->count())->toBe($rung);

    wp15bWrites('now short of breath too');
    expect($chat->refresh()->urgent_seen_at)->toBeNull()
        ->and(DB::table('message_logs')->where('template_key', 'staff.danger_words')->count())->toBe($rung + 1);
    wp15bMinutes(15);
    expect(SupportFixtures::task('danger_message')->status)->toBe('open');
});

it('counts our answer as seen', function (): void {
    wp15bWrites('chest pain');
    $chat = SupportFixtures::chatOf($this->patient);
    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/close")->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/messages", ['body' => 'Call 999 now', 'urgent_at' => SupportFixtures::shown($this->office, $chat)]);
    expect($chat->refresh()->urgent_seen_at)->not->toBeNull();
});

it('wakes nobody when no phone is on the list, and still makes the task', function (): void {
    wp15bWrites('chest pain');
    wp15bMinutes(15);
    expect(DB::table('message_logs')->where('template_key', 'staff.danger_words')->count())->toBe(0)->and(SupportFixtures::task('danger_message')->status)->toBe('open');
});

it('lasts the night: with a danger word every minute the last round is not before eleven hours', function (): void {
    // From midnight in Dhaka, so it is one day of the pot.
    $this->clock->set('2027-01-15 18:00:00');
    SupportFixtures::wakes(5);
    MessageFixtures::parts(['night_alarm' => 100]);
    wp15bWrites('chest pain');
    $chat = SupportFixtures::chatOf($this->patient);
    $rounds = [];
    for ($minute = 0; $minute < 720; $minute++) {
        $before = DB::table('sms_day_pots')->where('pot', 'night_alarm')->value('parts');
        DB::table('support_threads')->where('id', $chat->id)->update(['urgent_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
        AlarmClockJob::dispatchSync();
        if (DB::table('sms_day_pots')->where('pot', 'night_alarm')->value('parts') !== $before) {
            $rounds[] = $minute;
        }
        $this->clock->advance('1 minute');
    }

    expect(end($rounds))->toBeGreaterThanOrEqual(660)
        ->and((int) DB::table('sms_day_pots')->where('pot', 'night_alarm')->value('parts'))->toBeLessThanOrEqual(100);
});

it('takes no phone from the general settings page', function (): void {
    $check = new AlarmPhones;
    expect(AlarmPhones::proofOf('+8801711000001'))->not->toBe(AlarmPhones::proofOf('+8801711000002'))
        ->and($check->keys())->toBe([AlarmPhones::KEY]);
});
