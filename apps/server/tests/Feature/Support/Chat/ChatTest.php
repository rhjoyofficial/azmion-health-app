<?php

declare(strict_types=1);

use App\Core\Notify\SmsByNotice;
use App\Modules\Support\Jobs\CloseQuietThreadsJob;
use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Support\Facades\DB;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SupportFixtures;

/*
 * The chat (plan-WP-15 decision 21): one open conversation per login, our answer, the end. Whoever wrote it reads it, and the office; nobody else.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
});

/** @return list<array{0: bool, 1: string}> what the person reads: ours or theirs, and the words */
function wp15bChatLines(): array
{
    return array_map(fn (array $line): array => [$line['isOurs'], $line['body']], SupportFixtures::page(test()->patient, '/app/support')['chat']['lines'] ?? []);
}

it('takes a message, shows it, and brings our answer to the person with one notice', function (): void {
    // Its SMS is off until the office wants it.
    MessageFixtures::setting(SmsByNotice::KEY, ['support' => true]);
    expect(SupportFixtures::page($this->patient, '/app/support')['chat'])->toBeNull();

    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'I cannot find my receipt'])->assertRedirect();
    $chat = SupportFixtures::chatOf($this->patient);
    $this->clock->advance('5 minutes');
    foreach (['We have it here.', 'It is on the page Payments.'] as $line) {
        SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/messages", ['body' => $line])->assertSessionHasNoErrors();
        $this->clock->advance('1 minute');
    }

    expect(wp15bChatLines())->toBe([[false, 'I cannot find my receipt'], [true, 'We have it here.'], [true, 'It is on the page Payments.']])
        ->and($chat->refresh()->status)->toBe('waiting_user')
        ->and($chat->first_reply_at?->toIso8601String())->toBe('2027-01-15T06:05:00+00:00')
        ->and($chat->assigned_to)->toBe($this->office->id)
        // Two lines, one notice, one SMS: the second line comes with the same news.
        ->and(DB::table('notifications')->where('user_id', $this->patient->id)->where('template_key', 'support.answered')->count())->toBe(1)
        ->and(DB::table('message_logs')->where('user_id', $this->patient->id)->where('template_key', 'support.answered')->count())->toBe(1);

    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'Thank you, and one more thing'])->assertRedirect();
    $this->clock->advance('1 minute');
    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/messages", ['body' => 'Go on.'])->assertSessionHasNoErrors();
    expect(DB::table('notifications')->where('user_id', $this->patient->id)->where('template_key', 'support.answered')->count())->toBe(2);
});

it('never tells the person who of us wrote', function (): void {
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'Hello']);
    SupportFixtures::post($this->office, '/admin/support/threads/'.SupportFixtures::chatOf($this->patient)->id.'/messages', ['body' => 'Good morning']);

    expect(json_encode(SupportFixtures::page($this->patient, '/app/support')))->not->toContain('Nadia');
});

it('keeps the words sealed and opens a new conversation after the end of the last', function (): void {
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'My first question']);
    $first = SupportFixtures::chatOf($this->patient);
    SupportFixtures::post($this->office, "/admin/support/threads/{$first->id}/close")->assertSessionHasNoErrors();
    SupportFixtures::post($this->office, "/admin/support/threads/{$first->id}/messages", ['body' => 'Too late'])->assertSessionHasErrors('body');
    expect(SupportFixtures::page($this->patient, '/app/support')['chat']['isClosed'])->toBeTrue();
    $this->clock->advance('1 minute');
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'My second question']);

    expect(SupportThread::query()->where('user_id', $this->patient->id)->count())->toBe(2)
        ->and(wp15bChatLines())->toBe([[false, 'My second question']])
        ->and(implode(DB::table('support_messages')->pluck('body_enc')->all()))->not->toContain('question');
});

it('writes the same press once', function (): void {
    foreach ([1, 2] as $press) {
        SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'Only once'], '0191b1c0-0000-7000-8000-000000000001');
    }
    expect(SupportMessage::query()->count())->toBe(1);
});

it('refuses an empty and a very long message, and one without a key', function (): void {
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => '   '])->assertSessionHasErrors('body');
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => str_repeat('ক', 2001)])->assertSessionHasErrors('body');
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'Hello'], '')->assertStatus(400);
    expect(SupportMessage::query()->count())->toBe(0);
});

it('lets our people send only addresses of our own pages', function (string $words, bool $isFine): void {
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'Hello']);
    $answer = SupportFixtures::post($this->office, '/admin/support/threads/'.SupportFixtures::chatOf($this->patient)->id.'/messages', ['body' => str_replace('OURS', rtrim((string) config('app.url'), '/'), $words)]);

    $isFine ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors('body');
})->with([
    'our page' => ['Look at OURS/bn/faq.', true],
    'no address' => ['Take it at 9.30, then call us.', true],
    'another site' => ['Look at https://example.com/faq', false],
    'without http' => ['Go to example.com now', false],
    'hidden behind ours' => ['OURS.example.com/pay', false],
]);

it('closes a chat that nobody went on with, a week after our answer, and never one that waits for us', function (): void {
    MessageFixtures::setting('support.auto_close_days', 7);
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'Hello']);
    $answered = SupportFixtures::chatOf($this->patient);
    SupportFixtures::post($this->office, "/admin/support/threads/{$answered->id}/messages", ['body' => 'Good morning']);
    $other = SupportFixtures::patient('Karim Mia');
    SupportFixtures::post($other, '/app/support/messages', ['body' => 'I wait']);

    $this->clock->advance('6 days 23 hours');
    CloseQuietThreadsJob::dispatchSync();
    expect($answered->refresh()->status)->toBe('waiting_user');
    $this->clock->advance('1 hour');
    CloseQuietThreadsJob::dispatchSync();
    expect($answered->refresh()->status)->toBe('closed')->and(SupportFixtures::chatOf($other)->status)->toBe('open');
});

it('shows the office who waits longest, and one conversation with its access log and a masked number', function (): void {
    $names = ['Rahima Begum' => $this->patient, 'Karim Mia' => SupportFixtures::patient('Karim Mia')];
    foreach ($names as $name => $user) {
        SupportFixtures::post($user, '/app/support/messages', ['body' => "I am {$name}"]);
        $this->clock->advance('1 minute');
    }
    $list = SupportFixtures::page($this->office, '/admin/support')['list']['data'];
    expect(array_column($list, 'name'))->toBe(array_keys($names))->and(json_encode($list))->not->toContain('I am');

    $chat = SupportFixtures::chatOf($this->patient);
    $page = SupportFixtures::page($this->office, "/admin/support/threads/{$chat->id}");
    $phone = (string) $this->patient->phone_enc;
    expect($page['thread']['lines'][0]['body'])->toBe('I am Rahima Begum')
        ->and(json_encode($page['thread']))->not->toContain(substr($phone, -8))
        ->and(DB::table('access_logs')->where('subject_type', 'support_threads')->where('subject_id', $chat->id)->where('user_id', $this->office->id)->count())->toBe(1);

    SupportFixtures::post($this->office, "/admin/support/threads/{$chat->id}/number")->assertOk()->assertJson(['phone' => $phone]);
    expect(DB::table('audit_logs')->where('action', 'support.number_shown')->where('subject_id', $chat->id)->count())->toBe(1);
});

it('is closed to everybody else', function (): void {
    SupportFixtures::post($this->patient, '/app/support/messages', ['body' => 'Between us']);
    $url = '/admin/support/threads/'.SupportFixtures::chatOf($this->patient)->id;

    foreach ([['FIN'], ['CE'], ['ML']] as $roles) {
        SupportFixtures::get(SupportFixtures::staff($roles), $url)->assertForbidden();
    }
    SupportFixtures::get($this->office, '/admin/support/threads/0191b1c0-0000-7000-8000-000000000001')->assertNotFound();
    expect(json_encode(SupportFixtures::page(SupportFixtures::patient('Another Person'), '/app/support')))->not->toContain('Between us');
    // A patient has no door to the pages of the office.
    PeopleFixtures::web($this->patient);
    expect(PeopleFixtures::visit($url)->getStatusCode())->not->toBe(200);
});
