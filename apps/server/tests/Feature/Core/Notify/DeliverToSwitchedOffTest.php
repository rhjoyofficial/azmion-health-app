<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\Time\TestClock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Core\Notify\NotifyFixtures as F;
use Tests\Support\FlowsFixtures;

/*
 * plan-WP-08 decision 51: nothing goes out to a switched-off person, and nothing about one, except what guards the
 * account (`security.`) and what the managers of a switched-off child must hear (`accounts.`). The in-app row is always
 * written and waits for the return.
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
    Log::spy();
});

function offTemplates(string $key): void
{
    foreach (['in_app', 'push', 'email', 'sms'] as $channel) {
        F::template($channel, 'en', 'Something happened.', $channel === 'sms' ? null : 'News', $key);
    }
}

/** @return array{0: Notification, 1: int} the row, and how many e-mails really left */
function offNotify(User $user, string $key, ?string $personId = null): array
{
    offTemplates($key);
    app(Notifier::class)->notify($user, $key, [], personId: $personId, locale: 'en');

    return [Notification::query()->sole(), count(app('mailer')->getSymfonyTransport()->messages()->all())];
}

it('sends nothing but the in-app row to a login that is closed or was closed when it was locked', function (string $status): void {
    DB::table('users')->where('id', $this->user->id)->update(['status' => $status, 'closed_at' => now()]);

    [$row, $mails] = offNotify($this->user, 'booking.confirmed');

    // Each channel is finished, so no later run sends it after the return either.
    expect($mails)->toBe(0)
        ->and($row->push_status)->toBe('skipped')
        ->and($row->delivered_channels)->toBe([NotifyChannel::InApp, NotifyChannel::Push, NotifyChannel::Sms, NotifyChannel::Email])
        ->and($row->read_at)->toBeNull();
    Log::shouldNotHaveReceived('info', ['notify.sms', Mockery::any()]);
    Log::shouldNotHaveReceived('info', ['notify.push', Mockery::any()]);
})->with(['closed', 'locked']);

it('still sends what guards the account', function (): void {
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'closed', 'closed_at' => now()]);

    [$row, $mails] = offNotify($this->user, 'security.pin_reset');

    expect($mails)->toBe(1)->and($row->push_status)->toBe('sent');
    Log::shouldHaveReceived('info')->with('notify.sms', Mockery::any())->once();
});

it('sends nothing about a switched-off person to anybody, except accounts news for the managers', function (string $key, int $sent): void {
    $this->off->append($this->person);

    [$row, $mails] = offNotify($this->user, $key, $this->person);

    expect($mails)->toBe($sent)->and($row->push_status)->toBe($sent === 1 ? 'sent' : 'skipped');
})->with([
    'a reminder' => ['booking.reminder', 0], 'a look-alike' => ['accountsnews.offer', 0],
    'the wait of a child' => ['accounts.dependant_deletion_accepted', 1], 'security' => ['security.new_sign_in', 1],
]);

it('sends as always to an open login about a person who is not off', function (): void {
    [$row, $mails] = offNotify($this->user, 'booking.reminder', $this->person);

    expect($mails)->toBe(1)->and($row->push_status)->toBe('sent');
});

/* Review RW8F0: the exception is for a child, whom others answer for; the news of a switched-off adult is their own. */
it('sends accounts news about a switched-off child, and none about a switched-off adult', function (string $whose, int $sent): void {
    $person = FlowsFixtures::person(User::factory()->create());
    if ($whose === 'a child') {
        DB::table('persons')->where('id', $person)->update(['user_id' => null]);
    }
    $this->off->append($person);

    [$row, $mails] = offNotify($this->user, 'accounts.dependant_deletion_accepted', $person);

    expect($mails)->toBe($sent)->and($row->push_status)->toBe($sent === 1 ? 'sent' : 'skipped')
        ->and($row->delivered_channels)->toContain(NotifyChannel::InApp);
})->with([['a child', 1], ['an adult', 0]]);
