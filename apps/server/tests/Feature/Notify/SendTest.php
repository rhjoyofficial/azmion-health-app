<?php

declare(strict_types=1);

use App\Core\Notify\Events\MessageSent;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Notify\Sms\SmsMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * Take, send, write (plan-WP-15 decision 2): what each answer of the service does to the row, and what a row never does.
 */

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
    $this->outbox = app(Outbox::class);
});

function sendParts(string $pot = 'normal'): int
{
    return (int) DB::table('sms_day_pots')->where('pot', $pot)->value('parts');
}

describe('yes', function (): void {
    it('writes who took it, when, and how many parts, and tells it', function (): void {
        Event::fake([MessageSent::class]);
        $about = new MessageAbout('ring', (string) Str::uuid7());
        $id = $this->outbox->sms(OutgoingSms::toLogin($this->user->id, 'test.message', str_repeat('ক', 71), about: $about));

        expect(MessageFixtures::row($id))
            ->status->toBe('sent')
            ->provider->toBe('test_company')
            ->provider_ref->toBe('T-1')
            ->parts->toBe(2)
            ->to_masked->toBe('*******099')
            ->reason->toBeNull()
            ->and(MessageFixtures::row($id)->sent_at?->equalTo($this->clock->now()))->toBeTrue()
            ->and($this->sms->handed[0])->toEqual(new SmsMessage(MessageFixtures::NUMBER, str_repeat('ক', 71), $id))
            ->and(sendParts())->toBe(2);
        Event::assertDispatched(MessageSent::class, fn (MessageSent $sent): bool => $sent->messageId === $id && $sent->about == $about);
    });

    it('believes the service when it counts other parts', function (): void {
        $this->sms->says(SmsAnswer::accepted('T-1', parts: 3));
        $id = $this->outbox->sms(MessageFixtures::to($this->user));

        expect(MessageFixtures::row($id)->parts)->toBe(3);
    });

    it('sends only after the transaction that wrote it, and never when that one is taken back', function (): void {
        try {
            DB::transaction(function (): void {
                $this->outbox->sms(MessageFixtures::to($this->user));
                expect($this->sms->handed)->toBe([]);
                throw new RuntimeException('taken back');
            });
        } catch (RuntimeException) {
        }
        expect($this->sms->handed)->toBe([])->and(MessageLog::query()->count())->toBe(0);

        DB::transaction(fn () => $this->outbox->sms(MessageFixtures::to($this->user)));
        expect($this->sms->handed)->toHaveCount(1);
    });
});

describe('no', function (): void {
    it('tries again after 30 seconds, 2 and 10 minutes, then ends as failed', function (): void {
        $this->sms->says(SmsAnswer::refused('wrong_number'));
        $id = $this->outbox->sms(MessageFixtures::to($this->user));

        foreach ([[30, 1], [120, 2], [600, 3]] as [$seconds, $tries]) {
            expect(MessageFixtures::row($id))->status->toBe('waiting')->attempts->toBe($tries)->reason->toBeNull();
            $this->clock->advance('PT'.($seconds - 1).'S');
            SendMessage::dispatchSync($id);
            expect($this->sms->handed)->toHaveCount($tries);
            $this->clock->advance('PT1S');
            SendMessage::dispatchSync($id);
            expect($this->sms->handed)->toHaveCount($tries + 1);
        }

        expect(MessageFixtures::row($id))->status->toBe('failed')->attempts->toBe(4)->reason->toBe('wrong_number')
            // The parts of one message, not of four.
            ->and(sendParts())->toBe(1);
        MessageFixtures::minute();
        expect($this->sms->handed)->toHaveCount(4);
    });

    it('goes with the next try when the service takes it then', function (): void {
        $this->sms->says(SmsAnswer::refused('no_credit'), SmsAnswer::accepted('T-9'));
        $id = $this->outbox->sms(MessageFixtures::to($this->user));
        $this->clock->advance('PT30S');
        MessageFixtures::minute();

        expect(MessageFixtures::row($id))->status->toBe('sent')->provider_ref->toBe('T-9')->attempts->toBe(1);
    });
});

describe('silence', function (): void {
    it('is unknown, whatever broke, and nobody sends an ordinary message again', function (SmsAnswer|Closure $silence): void {
        $this->sms->says($silence);
        $id = $this->outbox->sms(MessageFixtures::to($this->user));
        expect(MessageFixtures::row($id))->status->toBe('unknown')->sent_at->toBeNull();

        foreach (range(1, 5) as $_) {
            $this->clock->advance('PT5M');
            MessageFixtures::minute();
            MessageFixtures::lookAfter($id);
            SendMessage::dispatchSync($id);
        }

        expect($this->sms->handed)->toHaveCount(1)->and(MessageFixtures::row($id)->status)->toBe('unknown');
    })->with([
        'it says so' => [SmsAnswer::unknown()],
        'the line breaks' => [fn (): Closure => function (): SmsAnswer {
            throw new RuntimeException('Connection reset by peer');
        }],
        'its class has a fault' => [fn (): Closure => function (): SmsAnswer {
            throw new TypeError('answer is not readable');
        }],
    ]);

    it('asks for a ring after 45 seconds and sends it once more', function (): void {
        $this->sms->says(SmsAnswer::unknown(), SmsAnswer::accepted('T-2'));
        $id = $this->outbox->sms(MessageFixtures::to($this->user, Pot::Urgent));
        MessageFixtures::lookAfter($id);
        expect($this->sms->handed)->toHaveCount(1);

        $this->clock->advance('PT45S');
        MessageFixtures::lookAfter($id);

        expect($this->sms->asked)->toBe([$id])
            ->and($this->sms->handed)->toHaveCount(2)
            ->and(MessageFixtures::row($id))->status->toBe('sent')->again_after_unknown->toBe(1)
            // It may have gone out twice, so it is counted twice.
            ->and(sendParts('urgent'))->toBe(2);
    });
});

describe('later', function (): void {
    it('waits as long as the service says, uses up no try and takes no parts again', function (): void {
        $this->sms->says(SmsAnswer::later(7), SmsAnswer::later(), SmsAnswer::accepted('T-3'));
        $id = $this->outbox->sms(MessageFixtures::to($this->user));
        expect(MessageFixtures::row($id))->status->toBe('waiting')->attempts->toBe(0)
            ->and(MessageFixtures::row($id)->due_at?->equalTo($this->clock->now()->addSeconds(7)))->toBeTrue();

        $this->clock->advance('PT7S');
        MessageFixtures::minute();
        // It named no time: five seconds.
        expect(MessageFixtures::row($id)->due_at?->equalTo($this->clock->now()->addSeconds(5)))->toBeTrue();

        $this->clock->advance('PT5S');
        MessageFixtures::minute();
        expect(MessageFixtures::row($id))->status->toBe('sent')->attempts->toBe(0)->and(sendParts())->toBe(1);
    });

    it('ends when the message is not worth sending any more', function (): void {
        $this->sms->says(SmsAnswer::later(30));
        $id = $this->outbox->sms(MessageFixtures::to($this->user, validUntil: $this->clock->now()->addMinute()));
        foreach (range(1, 3) as $_) {
            $this->clock->advance('PT30S');
            MessageFixtures::minute();
        }

        expect(MessageFixtures::row($id))->status->toBe('skipped')->reason->toBe('too_late')->and($this->sms->handed)->toHaveCount(2);
    });
});

describe('the number', function (): void {
    it('is read when the message leaves, not when it is written', function (): void {
        $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user));
        expect(MessageFixtures::row($id)->to_hash)->toBeNull();
        $new = MessageFixtures::login('+8801811000088');
        DB::table('users')->where('id', $this->user->id)->update(['phone_enc' => null, 'phone_hash' => null]);
        DB::table('users')->where('id', $this->user->id)->update(['phone_enc' => $new->getRawOriginal('phone_enc')]);

        SendMessage::dispatchSync($id);

        expect($this->sms->numbers())->toBe(['+8801811000088'])->and(MessageFixtures::row($id)->to_masked)->toBe('*******088');
    });

    it('never gets a second try when the login has another number by then', function (string $after): void {
        $this->sms->says($after === 'later' ? SmsAnswer::later(5) : SmsAnswer::unknown());
        $id = $this->outbox->sms(MessageFixtures::to($this->user, Pot::Urgent));
        $old = $this->user;
        $old->phone_enc = '+8801811000088';
        $old->save();

        $this->clock->advance('PT45S');
        $after === 'later' ? SendMessage::dispatchSync($id) : MessageFixtures::lookAfter($id);
        MessageFixtures::minute();

        expect($this->sms->numbers())->toBe([MessageFixtures::NUMBER])
            ->and(MessageFixtures::row($id)->reason)->toBe('number_changed')
            // After "later" we know that nothing went out. After silence we do not, and the row keeps saying so.
            ->and(MessageFixtures::row($id)->status)->toBe($after === 'later' ? 'skipped' : 'unknown');
    })->with(['later', 'unknown']);

    it('of somebody who is no login stays sealed on the row until it has ended', function (): void {
        $id = MessageFixtures::rowOnly(OutgoingSms::toNumber(MessageFixtures::NUMBER, 'test.message', 'Hello', Pot::Urgent, userId: $this->user->id));
        // The login moves on; the text was for the old number.
        $this->user->phone_enc = '+8801811000088';
        $this->user->save();
        $raw = DB::table('message_logs')->where('id', $id)->value('to_enc');
        expect($raw)->toBeString()->not->toContain('1711000099');

        $this->sms->says(SmsAnswer::later(5), SmsAnswer::accepted('T-2'));
        SendMessage::dispatchSync($id);
        $this->clock->advance('PT5S');
        SendMessage::dispatchSync($id);

        expect($this->sms->numbers())->toBe([MessageFixtures::NUMBER, MessageFixtures::NUMBER])
            ->and(MessageFixtures::row($id))->status->toBe('sent')->to_enc->toBeNull();
    });

    it('leaves the row in every end', function (SmsAnswer $answer, string $status): void {
        $this->sms->says($answer);
        $id = $this->outbox->sms(OutgoingSms::toNumber(MessageFixtures::NUMBER, 'test.message', 'Hello', Pot::Normal));
        foreach (range(1, 4) as $_) {
            $this->clock->advance('PT10M');
            MessageFixtures::minute();
        }

        expect(MessageFixtures::row($id))->status->toBe($status)->to_enc->toBeNull();
    })->with(['yes' => [SmsAnswer::accepted('T-1'), 'sent'], 'no' => [SmsAnswer::refused('wrong_number'), 'failed'], 'silence' => [SmsAnswer::unknown(), 'unknown']]);

    it('that is missing ends the row', function (): void {
        $user = MessageFixtures::login('+8801811000077');
        DB::table('users')->where('id', $user->id)->update(['phone_enc' => null, 'phone_hash' => null, 'email' => 'a@example.com']);
        $id = $this->outbox->sms(MessageFixtures::to($user));

        expect(MessageFixtures::row($id))->status->toBe('skipped')->reason->toBe('no_number');
    });
});

describe('the text', function (): void {
    it('is never handed over empty: an erasure between writing and taking', function (Pot $pot): void {
        $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user, $pot));
        DB::table('message_logs')->where('id', $id)->update(['body_enc' => null]);

        SendMessage::dispatchSync($id);

        expect($this->sms->handed)->toBe([])->and(MessageFixtures::row($id))->status->toBe('skipped')->reason->toBe('no_text');
    })->with([[Pot::Normal], [Pot::Urgent]]);

    it('is never handed over empty: an erasure between two tries', function (): void {
        $this->sms->says(SmsAnswer::unknown());
        $id = $this->outbox->sms(MessageFixtures::to($this->user, Pot::Critical));
        DB::table('message_logs')->where('id', $id)->update(['body_enc' => null]);
        $this->clock->advance('PT45S');
        MessageFixtures::lookAfter($id);

        expect($this->sms->handed)->toHaveCount(1)->and(MessageFixtures::row($id))->status->toBe('unknown')->reason->toBe('no_text');
    });
});

it('keeps saying that a first try may have gone out, when the second one ends', function (): void {
    $this->sms->says(SmsAnswer::unknown(), SmsAnswer::later(30));
    $id = $this->outbox->sms(MessageFixtures::to($this->user, Pot::Urgent, validUntil: $this->clock->now()->addMinutes(2), mustArrive: true));
    $this->clock->advance('PT45S');
    MessageFixtures::lookAfter($id);
    expect(MessageFixtures::row($id))->status->toBe('waiting')->again_after_unknown->toBe(1);
    $this->clock->advance('PT2M');
    MessageFixtures::minute();

    expect(MessageFixtures::row($id))->status->toBe('skipped')->reason->toBe('after_unknown_too_late')
        // Whoever follows it up treats it like one that is unknown.
        ->and(MessageLog::query()->needsFollowUp()->pluck('id')->all())->toBe([$id]);
});

describe('the service', function (): void {
    it('that is not there ends the row, and never says sent', function (): void {
        app()->forgetInstance(SmsGateway::class);
        MessageFixtures::setting('system.sample_mode', false);
        $id = $this->outbox->sms(MessageFixtures::to($this->user));

        expect(MessageFixtures::row($id))->status->toBe('skipped')->reason->toBe('no_service')->provider->toBeNull();
    });

    it('that took the message is asked, also when we have another one by then', function (): void {
        $old = $this->sms;
        config(['sms.services' => ['test_company' => 'sms.old_company']]);
        app()->instance('sms.old_company', $old);
        $id = MessageFixtures::rowOnly(MessageFixtures::to($this->user));
        $delivery = app(MessageDelivery::class);
        $delivery->send($delivery->take($id));

        $new = FakeSmsGateway::bind('new_company');
        $old->knows($id, SmsAnswer::accepted('T-77'));
        $this->clock->advance('PT2M');
        MessageFixtures::minute();

        expect($old->asked)->toBe([$id])->and($new->asked)->toBe([])
            ->and(MessageFixtures::row($id))->status->toBe('sent')->provider->toBe('test_company')->provider_ref->toBe('T-77');
    });

    it('is named with its number: two companies may use the same one', function (): void {
        $this->sms->says(SmsAnswer::accepted('4711'));
        $first = $this->outbox->sms(MessageFixtures::to($this->user));
        FakeSmsGateway::bind('new_company')->says(SmsAnswer::accepted('4711'));
        $second = $this->outbox->sms(MessageFixtures::to($this->user));

        expect(MessageLog::query()->ofService('test_company', '4711')->pluck('id')->all())->toBe([$first])
            ->and(MessageLog::query()->ofService('new_company', '4711')->pluck('id')->all())->toBe([$second]);
    });
});

describe('waiting for the answer', function (): void {
    it('says only of a message that was taken that it was handed over', function (SmsAnswer $answer, MessageState $state, bool $handedOver): void {
        $this->sms->says($answer);
        $got = $this->outbox->smsNow(MessageFixtures::to($this->user));

        expect($got)->toBe($state)->and($got->handedOver())->toBe($handedOver);
    })->with([
        'yes' => [SmsAnswer::accepted('T-1'), MessageState::Sent, true],
        'no, and it is tried again by itself' => [SmsAnswer::refused('no_credit'), MessageState::Waiting, false],
        'later' => [SmsAnswer::later(5), MessageState::Waiting, false],
        'silence' => [SmsAnswer::unknown(), MessageState::Unknown, false],
    ]);

    it('says skipped without a service, and with an empty pot', function (): void {
        MessageFixtures::parts(['normal' => 1]);
        expect($this->outbox->smsNow(MessageFixtures::to($this->user)))->toBe(MessageState::Sent)
            ->and($this->outbox->smsNow(MessageFixtures::to($this->user)))->toBe(MessageState::Skipped);
    });
});
