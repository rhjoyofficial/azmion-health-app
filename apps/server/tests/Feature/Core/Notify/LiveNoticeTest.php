<?php

declare(strict_types=1);

use App\Core\Notify\Events\NotificationCreated;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\MessageFixtures;

/*
 * An open page of the same login hears that there is a new notice (plan-WP-15 decision 16): an id and a key, no text, and only once
 * the notice stands.
 */

beforeEach(function (): void {
    MessageFixtures::boot();
    $this->user = MessageFixtures::login();
});

it('says that there is a new one, by its id and its key and without a word of it', function (): void {
    Event::fake([NotificationCreated::class]);
    $booking = (string) Str::uuid7();
    $notice = app(Notifier::class)->notify($this->user, 'booking.moved', ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00'], new NotificationLink('booking', $booking));

    Event::assertDispatchedTimes(NotificationCreated::class, 1);
    Event::assertDispatched(NotificationCreated::class, fn (NotificationCreated $live): bool => $live->broadcastOn()->name === 'private-users.'.$this->user->id
        && $live->broadcastAs() === 'notification.created'
        && $live->broadcastWith() === ['id' => $notice?->id, 'type' => 'booking', 'title_key' => 'booking.moved']);
});

it('says nothing of a notice that was taken back, and stops nothing when the live line is down', function (): void {
    $heard = 0;
    Event::listen(NotificationCreated::class, function () use (&$heard): void {
        $heard++;

        throw new RuntimeException('the queue is down');
    });
    rescue(fn () => DB::transaction(function (): void {
        app(Notifier::class)->notify($this->user, 'booking.moved', ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00']);

        throw new RuntimeException('taken back');
    }), report: false);
    expect($heard)->toBe(0);

    expect(app(Notifier::class)->notify($this->user, 'booking.moved', ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00']))->not->toBeNull()
        ->and($heard)->toBe(1);
});

it('lets a login listen only to itself, while it is open', function (): void {
    $rule = Broadcast::driver()->getChannels()->get('users.{id}');
    $other = User::factory()->create();

    expect($rule($this->user, $this->user->id))->toBeTrue()
        ->and($rule($this->user, $other->id))->toBeFalse()
        ->and($rule($this->user->forceFill(['status' => 'locked']), $this->user->id))->toBeFalse();
});
