<?php

declare(strict_types=1);

use App\Core\Notify\Circle;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingMail;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * Nobody who was made up gets a real message (plan-WP-05, plan-WP-15 I26): not by SMS, not by mail, not by a code, whatever way it
 * takes. Outside sample mode with a real service bound, the row ends as `sample`; and nothing that is real is stopped by it.
 */

const SAMPLE_NUMBER = '+8801300000007';

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    MessageFixtures::setting('system.sample_mode', false);
    $this->sample = User::factory()->withPhone('+8801711000071')->create(['is_sample' => true])->refresh();
    $this->real = MessageFixtures::login();
});

function sampleRow(string $id): string
{
    MessageFixtures::send($id);
    $row = MessageFixtures::row($id);

    return trim("{$row->status} {$row->reason}");
}

it('hands no SMS to a service', function (string $way): void {
    $person = Person::factory()->create(['is_sample' => true]);
    $id = MessageFixtures::rowOnly(match ($way) {
        'a sample login' => MessageFixtures::to($this->sample),
        'a number of the sample block' => OutgoingSms::toNumber(SAMPLE_NUMBER, 'staff.invite', 'Hello.', Pot::Urgent),
        'the number of a sample login' => OutgoingSms::toNumber('+8801711000071', 'staff.invite', 'Hello.', Pot::Urgent),
        'a real login about a sample person' => OutgoingSms::toLogin($this->real->id, 'security.pin_locked', 'Hello.', Pot::Urgent, Circle::Login, $person->id),
    });

    expect(sampleRow($id))->toBe('skipped sample')->and($this->sms->handed)->toBe([]);
})->with(['a sample login', 'a number of the sample block', 'the number of a sample login', 'a real login about a sample person']);

it('hands no code to a service', function (string $number): void {
    $state = app(Outbox::class)->code($number, 'Your code is 123456', 'otp.code', Pot::CodeNew, (string) Str::uuid7());

    expect($state)->toBe(MessageState::Skipped)->and(MessageLog::query()->sole())->reason->toBe('sample')->body_enc->toBeNull()->and($this->sms->handed)->toBe([]);
})->with([SAMPLE_NUMBER, '+8801711000071']);

it('hands no mail to a service outside a developer PC', function (): void {
    Mail::fake();
    app()->detectEnvironment(fn (): string => 'production');
    $this->sample->forceFill(['email' => 'made-up@example.test'])->save();
    $id = (string) Queue::fakeFor(fn (): ?string => app(Outbox::class)->mail(new OutgoingMail($this->sample->id, 'staff.invite', 'Hello', 'Hello.', Circle::Login)));

    expect(sampleRow($id))->toBe('skipped sample');
    Mail::assertNothingSent();
});

it('stops nobody real', function (): void {
    expect(sampleRow(MessageFixtures::rowOnly(MessageFixtures::to($this->real))))->toBe('sent')->and($this->sms->numbers())->toBe([MessageFixtures::NUMBER]);
});
