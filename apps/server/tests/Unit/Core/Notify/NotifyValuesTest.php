<?php

declare(strict_types=1);

use App\Core\Notify\Models\ChannelList;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\NotifyChannel;

it('accepts a deep link of type and uuid only', function (): void {
    $link = new NotificationLink('booking', '01a26990-0000-7000-8000-000000000001');

    expect($link->toArray())->toBe(['type' => 'booking', 'id' => '01a26990-0000-7000-8000-000000000001']);
});

it('refuses a deep link that could carry text', function (string $type, string $id): void {
    expect(fn () => new NotificationLink($type, $id))->toThrow(InvalidArgumentException::class);
})->with([
    'type with spaces' => ['booking with Dr. Rahman', '01a26990-0000-7000-8000-000000000001'],
    'id that is not a uuid' => ['booking', 'BKG-2027-000012'],
]);

it('sorts and de-duplicates channels in one fixed order', function (): void {
    expect(NotifyChannel::sorted([NotifyChannel::Email, NotifyChannel::InApp, NotifyChannel::Email, NotifyChannel::Push]))
        ->toBe([NotifyChannel::InApp, NotifyChannel::Push, NotifyChannel::Email]);
});

it('reads and writes a PostgreSQL text array of channels', function (): void {
    $cast = new ChannelList;
    $model = new Notification;

    expect($cast->set($model, 'channels', [NotifyChannel::InApp, NotifyChannel::Sms], []))->toBe('{in_app,sms}')
        ->and($cast->get($model, 'channels', '{in_app,sms}', []))->toBe([NotifyChannel::InApp, NotifyChannel::Sms])
        ->and($cast->get($model, 'channels', '{}', []))->toBe([])
        ->and(fn () => $cast->get($model, 'channels', '{in_app,fax}', []))->toThrow(ValueError::class)
        ->and(fn () => $cast->set($model, 'channels', ['in_app'], []))->toThrow(InvalidArgumentException::class);
});
