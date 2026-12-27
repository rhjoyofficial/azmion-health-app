<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Circle;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingMail;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\Time\TestClock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Core\Notify\NotifyFixtures as F;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;

/*
 * plan-WP-08 decision 51: nothing goes out to a switched-off person, and nothing about one, except what guards the
 * account (`security.`) and what the managers of a switched-off child must hear (`accounts.`). The in-app row is always
 * written and waits for the return. Seen here at a mail; for the SMS tests/Feature/Notify/AskedAgainTest.php.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    F::seedSettings();
    $this->user = User::factory()->create(['email' => 'karim@example.test']);
    $this->person = (string) Str::uuid7();
    $off = $this->off = new ArrayObject;
    app()->instance(SwitchedOffPeople::class, new class($off) implements SwitchedOffPeople
    {
        public function __construct(private readonly ArrayObject $off) {}

        public function isOff(string $personId): bool
        {
            return in_array($personId, $this->off->getArrayCopy(), true);
        }
    });
    app()->forgetInstance(AskAgain::class);
    $this->thing = MessageFixtures::thing();
});

/** @return array{0: Notification, 1: int, 2: string} the notice, how many mails really left, and what the row of the mail says */
function offNotify(User $user, string $key, ?string $personId = null, ?MessageAbout $about = null): array
{
    foreach (['in_app', 'push', 'email'] as $channel) {
        F::template($channel, 'en', 'Something happened.', 'News', $key);
    }
    app(Notifier::class)->notify($user, $key, [], personId: $personId, locale: 'en', channels: [NotifyChannel::InApp]);
    // The mail beside it: whose circle a notice has is not asked here, only who is switched off.
    app(Outbox::class)->mail(new OutgoingMail($user->id, $key, 'News', 'Something happened.', Circle::Login, $personId, $about ?? test()->thing));
    $row = DB::table('message_logs')->where('channel', 'email')->sole();

    return [Notification::query()->sole(), count(app('mailer')->getSymfonyTransport()->messages()->all()), trim("{$row->status} {$row->reason}")];
}

it('sends nothing but the in-app row to a login that is closed or was closed when it was locked', function (string $status): void {
    DB::table('users')->where('id', $this->user->id)->update(['status' => $status, 'closed_at' => now()]);

    [$notice, $mails, $end] = offNotify($this->user, 'booking.confirmed');

    // Its row has ended, so no later run sends it after the return either.
    expect($mails)->toBe(0)->and($end)->toBe('skipped switched_off')
        ->and($notice->delivered_channels)->toBe([NotifyChannel::InApp])
        ->and($notice->read_at)->toBeNull();
})->with(['closed', 'locked']);

it('still sends what guards the account', function (): void {
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'closed', 'closed_at' => now()]);

    expect(offNotify($this->user, 'security.pin_reset')[1])->toBe(1);
});

it('sends nothing about a switched-off person to anybody, except accounts news for the managers', function (string $key, int $sent): void {
    $this->off->append($this->person);

    expect(offNotify($this->user, $key, $this->person)[1])->toBe($sent);
})->with([
    'a reminder' => ['booking.reminder', 0], 'a look-alike' => ['accountsnews.offer', 0],
    'the wait of a child' => ['accounts.dependant_deletion_accepted', 1], 'security' => ['security.new_sign_in', 1],
]);

it('sends as always to an open login about a person who is not off', function (): void {
    [, $mails, $end] = offNotify($this->user, 'booking.reminder', $this->person);

    expect($mails)->toBe(1)->and($end)->toBe('logged');
});

/* Review RW8F0: the exception is for a child, whom others answer for; the news of a switched-off adult is their own. */
it('sends accounts news about a switched-off child, and none about a switched-off adult', function (string $whose, int $sent): void {
    $person = FlowsFixtures::person(User::factory()->create());
    if ($whose === 'a child') {
        DB::table('persons')->where('id', $person)->update(['user_id' => null]);
    }
    $this->off->append($person);

    [$notice, $mails] = offNotify($this->user, 'accounts.news_of_a_child', $person);

    expect($mails)->toBe($sent)->and($notice->delivered_channels)->toContain(NotifyChannel::InApp);
})->with([['a child', 1], ['an adult', 0]]);
