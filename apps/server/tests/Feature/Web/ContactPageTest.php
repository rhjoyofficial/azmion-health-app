<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Support\Jobs\RingAlarmJob;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\StaffAlarm;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\ComplaintFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;
use Tests\Support\SupportFixtures;

/*
 * The contact page (plan-WP-15 decision 32, T8, T15, T22): everybody gets a number, nothing goes to the phone that was typed, and a flood ends.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    config(['app.url' => SiteFixtures::PUBLIC_URL]);
    $this->withoutVite();
});

/** The page is opened, some seconds pass, the form goes. */
function wp15bContactSend(array $data = [], ?string $token = null): TestResponse
{
    $token ??= wp15bContactToken();
    test()->clock->advance('10 seconds');

    return test()->postJson('/en/contact', [
        'token' => $token, 'website' => '', 'topic' => 'question', 'name' => 'Karim Uddin', 'phone' => '01711000091', 'body' => 'Do you have a heart doctor on Fridays?', ...$data,
    ]);
}

function wp15bContactToken(): string
{
    return SiteFixtures::page(test()->get('/en/contact')->assertOk())['props']['token'];
}

it('takes a message without a login, answers with a number and sends nothing to anybody outside', function (): void {
    Mail::fake();
    $answer = wp15bContactSend(['email' => 'karim@example.org'])->assertCreated();
    $message = ContactMessage::query()->sole();

    expect($answer->json('number'))->toBe($message->number)->toMatch('/\AMSG-2027-\d{6}\z/')->and($answer->json('isDanger'))->toBeFalse()
        ->and($message->only(['topic', 'status', 'name_enc', 'phone_enc', 'email_enc', 'body_enc', 'locale']))->toBe([
            'topic' => 'question', 'status' => 'open', 'name_enc' => 'Karim Uddin', 'phone_enc' => '+8801711000091', 'email_enc' => 'karim@example.org',
            'body_enc' => 'Do you have a heart doctor on Fridays?', 'locale' => 'en',
        ])
        ->and($message->due_at->equalTo($message->created_at->addDay()))->toBeTrue()
        ->and(DB::table('message_logs')->count())->toBe(0)
        ->and(implode(' ', array_filter((array) DB::table('contact_messages')->first(), is_scalar(...))))->not->toContain('Karim')->not->toContain('1711000091')->not->toContain('heart');
    Mail::assertNothingOutgoing();
    expect($answer->headers->getCookies())->toBe([]);
});

it('is one message when the same form is sent twice, and says so when the words are others', function (): void {
    $token = wp15bContactToken();
    $first = wp15bContactSend([], $token)->assertCreated()->json('number');
    expect(wp15bContactSend([], $token)->assertCreated()->json('number'))->toBe($first)->and(ContactMessage::query()->count())->toBe(1);

    $other = wp15bContactSend(['body' => 'Another thing.'], $token)->assertConflict();
    expect($other->json('code'))->toBe('contact_sent')->and($other->json('title'))->toContain($first);
    wp15bContactSend(['body' => 'Another thing.'], $other->json('token'))->assertCreated();
    expect(ContactMessage::query()->count())->toBe(2);
});

it('refuses a machine, a form without its token and one that is a day old, each with a fresh token', function (): void {
    $refused = [
        fn () => wp15bContactSend(['website' => 'https://spam.example']),
        fn () => wp15bContactSend([], 'made up'),
        function (): TestResponse {
            $token = wp15bContactToken();
            test()->clock->advance('25 hours');

            return wp15bContactSend([], $token);
        },
        fn () => test()->postJson('/en/contact', ['token' => wp15bContactToken(), 'topic' => 'other', 'name' => 'A', 'phone' => '01711000091', 'body' => 'Too fast']),
    ];
    foreach ($refused as $send) {
        $answer = $send()->assertConflict();
        expect($answer->json('code'))->toBe('contact_form_old')->and($answer->json('token'))->toBeString();
    }
    expect(ContactMessage::query()->count())->toBe(0);
    wp15bContactSend([], $answer->json('token'))->assertCreated();
});

it('needs a name, words, a topic of ours and one way back', function (array $data, string $field): void {
    wp15bContactSend($data)->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect(ContactMessage::query()->count())->toBe(0);
})->with([
    'no way back' => [['phone' => ''], 'phone'],
    'not a number' => [['phone' => '12345'], 'phone'],
    'not an address' => [['phone' => '', 'email' => 'karim'], 'email'],
    'too long' => [['body' => str_repeat('a', 2001)], 'body'],
    'no words' => [['body' => '   '], 'body'],
    'no such topic' => [['topic' => 'spam'], 'topic'],
    'a name of two lines' => [['name' => "Karim\nUddin"], 'name'],
]);

it('takes three a day of one number, however it is typed, and five an hour of one address', function (): void {
    foreach (['01711000091', '+880 1711-000091', '০১৭১১০০০০৯১'] as $typed) {
        wp15bContactSend(['phone' => $typed])->assertCreated();
        $this->clock->advance('61 minutes');
    }
    $ofTheNumber = wp15bContactSend()->assertTooManyRequests();
    $this->clock->advance('1 day');
    wp15bContactSend()->assertCreated();

    $this->clock->advance('61 minutes');
    foreach (range(1, 5) as $n) {
        wp15bContactSend(['phone' => "0171200009{$n}"])->assertCreated();
    }
    $ofTheAddress = wp15bContactSend(['phone' => '01712000099'])->assertTooManyRequests();
    expect(ContactMessage::query()->count())->toBe(9);

    // Whoever types the number of somebody else hears nothing about it: both limits give one and the same answer.
    $said = fn (TestResponse $answer): array => [
        Arr::except((array) $answer->json(), ['request_id', 'instance']),
        // The count of the whole website goes down with every page of this address, whatever was typed.
        collect($answer->headers->all())->except(['date', 'x-request-id', 'x-ratelimit-remaining', 'x-ratelimit-reset'])->map(fn (array $values): string => implode(',', $values))->sortKeys()->all(),
    ];
    expect($said($ofTheNumber))->toBe($said($ofTheAddress))
        ->and($ofTheNumber->json('code'))->toBe('contact_enough')->and($ofTheNumber->json())->not->toHaveKey('errors')
        ->and($ofTheNumber->json('title'))->toBe('Too many messages came just now. Write again later.')
        ->and($ofTheNumber->headers->get('X-RateLimit-Limit'))->toBe('300')->and($ofTheNumber->headers->get('Retry-After'))->toBe('3600');
});

it('asks for a call when the limit is reached and we have a number', function (): void {
    app(SettingsService::class)->asSystem()->set('brand.support_phone', '09611-123456', SettingScope::global(), 'A real number in the test');
    foreach (range(1, 5) as $n) {
        wp15bContactSend(['phone' => "0171200009{$n}"])->assertCreated();
    }
    expect(wp15bContactSend(['phone' => '01712000099'])->assertTooManyRequests()->json('title'))->toBe('Too many messages came just now. Please call us.');
});

it('brings help in the same answer when a danger word is in it, and wakes our people', function (): void {
    SupportFixtures::dangerList();
    SupportFixtures::wakes(1);
    Queue::fake([RingAlarmJob::class]);
    $admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    $lead = SupportFixtures::staff(['ML'], 'Mina Lead');
    $office = SupportFixtures::staff();

    expect(wp15bContactSend(['topic' => 'complaint', 'body' => 'He has chest pain and nobody calls.'])->assertCreated()->json('isDanger'))->toBeTrue()
        ->and(ContactMessage::query()->sole()->urgent_at)->not->toBeNull()
        ->and(ComplaintFixtures::told(StaffAlarm::TEXT))->toEqualCanonicalizing([$admin->id, $lead->id])
        ->and(ComplaintFixtures::told(ComplaintNews::WAITING))->toEqualCanonicalizing([$admin->id, $lead->id])->not->toContain($office->id);
    Queue::assertPushed(RingAlarmJob::class);
});

it('says who we are, from the settings alone', function (): void {
    // The number the catalogue comes with is a sample, and nobody may call it.
    expect(SiteFixtures::page($this->get('/bn/contact')->assertOk())['props']['phone'])->toBeNull();
    MessageFixtures::setting('documents.issuer', ['name' => 'Dorodi Ltd', 'address' => 'Road 1, Dhaka', 'phone' => '', 'bin' => '123', 'email' => 'help@dorodi.example']);
    MessageFixtures::setting('brand.support_phone', '09612-345678');
    $props = SiteFixtures::page($this->get('/bn/contact')->assertOk())['props'];

    expect($props['company'])->toBe(['name' => 'Dorodi Ltd', 'address' => 'Road 1, Dhaka', 'email' => 'help@dorodi.example'])->and($props['phone'])->toBe('09612-345678')
        ->and($props['complaintsUrl'])->toBe('/app/complaints')->and(json_encode($props))->not->toContain('123');
});

it('knows the video it is opened from, and only a public one', function (): void {
    $this->clock = Videos::boot();
    $public = Videos::public(['language' => 'en', 'title' => 'Walking after a stroke']);
    $hidden = Videos::published(['language' => 'en']);
    $props = fn (string $id): array => SiteFixtures::page($this->get("/en/contact?video={$id}")->assertOk())['props'];

    expect($props($public->id))->toMatchArray(['topic' => 'shown_in_video', 'video' => ['id' => $public->id, 'title' => 'Walking after a stroke']])
        ->and($props($hidden->id))->toMatchArray(['topic' => null, 'video' => null]);
    wp15bContactSend(['topic' => 'shown_in_video', 'video' => $public->id])->assertCreated();
    wp15bContactSend(['topic' => 'shown_in_video', 'video' => $hidden->id])->assertCreated();
    wp15bContactSend(['topic' => 'other', 'video' => $public->id])->assertCreated();
    expect(ContactMessage::query()->orderBy('created_at')->orderBy('id')->pluck('video_id')->all())->toBe([$public->id, null, null]);
});
