<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\NothingToAsk;
use App\Core\Notify\OutgoingMail;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Payments\Models\Checkout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Core\Notify\NotifyFixtures;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

/*
 * News of a person never leaves the app without a circle that is asked again (plan-WP-15 decisions 8 and 9): not when the caller wants
 * no SMS, not when the key has no rule, and not when somebody forgot to name the person. Then the notice in the app stands alone and
 * the fault is reported.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    [$this->user, $this->person] = PeopleFixtures::patient();
    DB::table('users')->where('id', $this->user->id)->update(['email' => 'rahima@example.test']);
    $this->user->refresh();
    $this->thing = MessageFixtures::thing();
});

/** The first mail about a booking; none is published today. */
function hearsMailOf(string $key): void
{
    foreach (['in_app', 'sms', 'email'] as $channel) {
        if (! DB::table('notification_templates')->where('key', $key)->where('channel', $channel)->where('locale', 'en')->where('status', 'published')->exists()) {
            NotifyFixtures::template($channel, 'en', 'There is news. Open the app.', 'News', $key);
        }
    }
}

/** @param  array<string, mixed>  $more */
function hearsNotify(string $key, array $more = []): ?Notification
{
    $values = ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00'];

    return app(Notifier::class)->notify(...['user' => test()->user, 'templateKey' => $key, 'values' => $values, 'locale' => 'en', 'about' => test()->thing, ...$more]);
}

/** @return list<string> "channel circle status reason" */
function hearsRows(): array
{
    return MessageLog::query()->orderBy('id')->get()->map(fn (MessageLog $row): string => trim("{$row->channel} {$row->circle} {$row->status} {$row->reason}"))->all();
}

it('asks a caregiver again before a mail leaves, also when another login gets the SMS', function (bool $isRemoved, string $end): void {
    hearsMailOf('booking.moved');
    $caregiver = BookingFixtures::caregiver($this->person, ['profile', 'bookings']);
    DB::table('users')->where('id', $caregiver->id)->update(['email' => 'karim@example.test']);
    Queue::fakeFor(fn () => hearsNotify('booking.moved', ['user' => $caregiver->refresh(), 'personId' => $this->person->id, 'withSms' => false]));
    if ($isRemoved) {
        PeopleFixtures::web($caregiver);
        $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
        PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}", [], '/app/caregivers')->assertSessionHasNoErrors();
    }
    app()->forgetScopedInstances();
    MessageFixtures::send(MessageLog::query()->where('template_key', 'booking.moved')->sole()->id);

    expect(MessageLog::query()->where('template_key', 'booking.moved')->sole())->channel->toBe('email')->circle->toBe('side')
        ->and(trim(MessageLog::query()->where('template_key', 'booking.moved')->sole()->status.' '.MessageLog::query()->where('template_key', 'booking.moved')->sole()->reason))->toBe($end)
        ->and(app('mailer')->getSymfonyTransport()->messages()->count())->toBe($isRemoved ? 0 : 1);
})->with(['still a caregiver' => [false, 'logged'], 'removed meanwhile' => [true, 'skipped not_in_circle']]);

it('keeps in the app what is about a person and has no rule, and reports it', function (?array $channels): void {
    Exceptions::fake();
    hearsMailOf('test.no_rule');
    $notice = hearsNotify('test.no_rule', ['personId' => $this->person->id, 'channels' => $channels]);

    expect($notice?->channels)->toBe([NotifyChannel::InApp])->and(hearsRows())->toBe([]);
    Exceptions::assertReported(fn (LogicException $fault): bool => str_contains($fault->getMessage(), 'test.no_rule'));
})->with(['every channel' => [null], 'the mail by name' => [[NotifyChannel::Email]]]);

it('reports nothing about a notice that was for the app alone', function (): void {
    Exceptions::fake();
    hearsMailOf('test.no_rule');
    hearsNotify('test.no_rule', ['personId' => $this->person->id, 'channels' => [NotifyChannel::InApp]]);

    expect(Notification::query()->count())->toBe(1)->and(hearsRows())->toBe([]);
    Exceptions::assertNothingReported();
});

it('sends nothing for the side of a person whom the caller forgot to name, and reports it', function (string $key): void {
    Exceptions::fake();
    hearsMailOf($key);
    $notice = hearsNotify($key);

    expect($notice?->channels)->toBe([NotifyChannel::InApp])->and(hearsRows())->toBe([])->and($this->sms->handed)->toBe([]);
    Exceptions::assertReported(fn (LogicException $fault): bool => str_contains($fault->getMessage(), $key));
})->with(['booking.confirmed', 'booking.moved', 'booking.reminder_hour']);

it('asks who paid, with a person and without one, and sends nothing when the caller forgot what was paid', function (): void {
    Exceptions::fake();
    hearsMailOf(NoticeRules::PAYMENT_WORDS);
    $checkout = Checkout::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id]);
    app(AskAgain::class)->about('checkout', fn (): StillTrue => new NothingToAsk);
    $about = new MessageAbout('checkout', $checkout->id);
    [$other] = PeopleFixtures::patient('Karim Ali');
    DB::table('users')->where('id', $other->id)->update(['email' => 'karim@example.test']);

    hearsNotify(NoticeRules::PAYMENT_WORDS, ['about' => $about]);
    hearsNotify(NoticeRules::PAYMENT_WORDS, ['about' => $about, 'personId' => $this->person->id]);
    hearsNotify(NoticeRules::PAYMENT_WORDS, ['about' => $about, 'user' => $other->refresh()]);
    Exceptions::assertNothingReported();
    hearsNotify(NoticeRules::PAYMENT_WORDS, ['about' => null]);

    expect(hearsRows())->toBe(['email payer logged', 'email payer logged', 'email payer skipped not_in_circle'])->and(Notification::query()->count())->toBe(4);
    Exceptions::assertReported(LogicException::class);
});

it('has a rule for every mail that is published, but for those to our own staff', function (): void {
    $keys = DB::table('notification_templates')->where('channel', 'email')->where('status', 'published')->distinct()->pluck('key')->all();

    expect($keys)->not->toBe([])
        ->and(array_values(array_filter($keys, fn (string $key): bool => ! str_starts_with($key, 'staff.') && NoticeRules::of($key) === null)))->toBe([]);
});

it('takes no message whose circle is not named or cannot be asked', function (Closure $make): void {
    expect($make)->toThrow(LogicException::class);
})->with([
    'SMS, a person and no circle' => [fn () => OutgoingSms::toLogin('u', 'test.message', 'Hello.', Pot::Urgent, personId: 'p')],
    'SMS to the side of nobody' => [fn () => OutgoingSms::toLogin('u', 'test.message', 'Hello.', Pot::Urgent, Circle::Side)],
    'SMS about a payment that is not named' => [fn () => OutgoingSms::toLogin('u', 'test.message', 'Hello.', Pot::Urgent, Circle::Payer)],
    'mail, a person and no circle' => [fn () => new OutgoingMail('u', 'test.message', 'Hello', 'Hello.', personId: 'p')],
    'mail to the side of nobody' => [fn () => new OutgoingMail('u', 'test.message', 'Hello', 'Hello.', Circle::Side)],
    'mail about a payment that is not named' => [fn () => new OutgoingMail('u', 'test.message', 'Hello', 'Hello.', Circle::Payer, (string) Str::uuid7())],
]);
