<?php

declare(strict_types=1);

use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\SmsBrake;
use App\Models\User;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * How many SMS one login gets (`sms.per_person`), and how fast all of them go (`sms.per_second`; plan-WP-15 decisions 2 and 6).
 * What a person must get is neither counted against them nor held.
 */

beforeEach(function (): void {
    // 12:00 in Dhaka.
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
    MessageFixtures::setting('sms.per_person', ['normal_hour' => 2, 'normal_day' => 3, 'urgent_hour' => 2]);
});

function personSend(Pot $pot = Pot::Normal, ?User $user = null, string $key = 'booking.confirmed'): string
{
    $id = MessageFixtures::rowOnly(MessageFixtures::to($user ?? test()->user, $pot, key: $key));
    MessageFixtures::send($id);

    return trim(MessageFixtures::row($id)->status.' '.MessageFixtures::row($id)->reason);
}

it('gives a login so many in an hour and so many in a day, and takes no parts for the rest', function (): void {
    expect([personSend(), personSend(), personSend()])->toBe(['sent', 'sent', 'skipped person_limit']);

    $this->clock->advance('PT61M');
    expect([personSend(), personSend()])->toBe(['sent', 'skipped person_limit'])
        ->and((int) DB::table('sms_day_pots')->sum('parts'))->toBe(3);

    // 24 hours after the first two.
    $this->clock->advance('PT23H');
    expect([personSend(), personSend()])->toBe(['sent', 'sent']);
});

it('counts each login and each of the two pots for itself', function (): void {
    personSend();
    personSend();

    expect(personSend(user: MessageFixtures::login('+8801711000098')))->toBe('sent')
        ->and([personSend(Pot::Urgent), personSend(Pot::Urgent), personSend(Pot::Urgent)])->toBe(['sent', 'sent', 'skipped person_limit']);
});

it('never counts a dangerous value, the alarm of the night, or what a person must get in any case', function (): void {
    foreach (range(1, 4) as $_) {
        expect(personSend(Pot::Critical))->toBe('sent')->and(personSend(Pot::NightAlarm))->toBe('sent')->and(personSend(Pot::Urgent, key: 'security.new_sign_in'))->toBe('sent');
    }
    // They went, so an ordinary urgent text finds the hour used up, and those that must go still go.
    expect(personSend(Pot::Urgent))->toBe('skipped person_limit')->and(personSend(Pot::Urgent, key: 'security.pin_locked'))->toBe('sent');
});

it('tells the numbers of a staff account of a new number, also when the hour is used up, and keeps the words', function (string $key): void {
    personSend(Pot::Urgent);
    personSend(Pot::Urgent);
    expect(personSend(Pot::Urgent, key: 'staff.invite'))->toBe('skipped person_limit');

    StaffTexts::sendAfterCommit($this->user, '+8801911000001', $key, ['hours' => 24, 'link' => 'https://dorodi.test/admin/sign-in']);

    expect(MessageLog::query()->where('template_key', $key)->sole())->status->toBe('sent')->body_enc->not->toBeNull()
        ->and($this->sms->numbers())->toContain('+8801911000001');
})->with([StaffTexts::PHONE_CHANGED_OLD, StaffTexts::PHONE_CHANGED_NEW]);

it('counts what may have arrived, and not what was refused or never left', function (): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'), SmsAnswer::unknown(), SmsAnswer::accepted('T-1'));

    expect([personSend(), personSend(), personSend(), personSend()])->toBe(['waiting', 'unknown', 'sent', 'skipped person_limit']);
});

it('does not stop a message by itself at its next try', function (): void {
    $this->sms->says(SmsAnswer::refused('no_credit'), SmsAnswer::refused('no_credit'), SmsAnswer::accepted('T-1'));
    MessageFixtures::setting('sms.per_person', ['normal_hour' => 1, 'normal_day' => 1, 'urgent_hour' => 1]);
    personSend();
    foreach (range(1, 4) as $_) {
        $this->clock->advance('PT1M');
        MessageFixtures::minute();
    }

    expect($this->sms->handed)->toHaveCount(3);
});

describe('the brake', function (): void {
    beforeEach(function (): void {
        MessageFixtures::setting('sms.per_person', ['normal_hour' => 100, 'normal_day' => 100, 'urgent_hour' => 100]);
        MessageFixtures::setting('sms.per_second', 2);
    });

    it('lets only so many ordinary messages leave in one second; the others wait, lose no try and all go', function (): void {
        $ids = array_map(fn (): string => MessageFixtures::rowOnly(MessageFixtures::to($this->user)), range(1, 7));
        array_map(MessageFixtures::send(...), $ids);
        expect($this->sms->handed)->toHaveCount(2)
            ->and(DB::table('message_logs')->where('status', 'queued')->where('attempts', 0)->count())->toBe(5);

        foreach ([4, 6, 7] as $sent) {
            $this->clock->advance('PT1S');
            array_map(MessageFixtures::send(...), $ids);
            expect($this->sms->handed)->toHaveCount($sent);
        }
    });

    it('never holds a code, a ring or a dangerous value, and counts them', function (): void {
        foreach (range(1, 3) as $_) {
            expect(personSend(Pot::Urgent))->toBe('sent')->and(personSend(Pot::Critical))->toBe('sent')->and(personSend(Pot::NightAlarm))->toBe('sent')
                ->and(app(Outbox::class)->code('+8801911000001', 'Your code is 123456.', 'otp.sign_in', Pot::CodeKnown, (string) Str::uuid7()))->toBe(MessageState::Sent);
        }

        expect(personSend())->toBe('queued');
    });

    it('lets everything go when its count cannot be read', function (): void {
        $broken = Mockery::mock(Repository::class);
        $broken->shouldReceive('add')->andThrow(new RuntimeException('no cache'));
        app()->when(SmsBrake::class)->needs(Repository::class)->give(fn () => $broken);

        expect(app(Outbox::class)->code('+8801911000001', 'Your code is 123456.', 'otp.sign_in', Pot::CodeKnown, (string) Str::uuid7()))->toBe(MessageState::Sent)
            ->and(personSend())->toBe('sent');
    });

    it('is off at 0', function (): void {
        MessageFixtures::setting('sms.per_second', 0);

        expect(array_unique(array_map(fn (): string => personSend(), range(1, 5))))->toBe(['sent'])
            ->and(app(SmsBrake::class)->secondsToWait(Pot::Normal))->toBe(0);
    });

    it('leaves a message whose job was told to come later to nobody else meanwhile', function (): void {
        foreach (range(1, 3) as $_) {
            $last = MessageFixtures::rowOnly(MessageFixtures::to($this->user));
            MessageFixtures::send($last);
        }

        expect(MessageFixtures::row($last)->due_at?->greaterThan(now()))->toBeTrue();
    });
});
