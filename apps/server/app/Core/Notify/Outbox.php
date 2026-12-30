<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\Mail\MailSender;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Phone\BdPhone;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The one way out for every SMS (plan-WP-15 decision 1): first a row in `message_logs`, then it is sent. The row is the order,
 * the state and the proof in one.
 *
 *   $outbox->sms(OutgoingSms::toLogin(...))      writes the row in the transaction of the caller; a job sends it after the commit
 *   $outbox->smsNow(...)                         the same row, but the caller waits and gets the state; only in a job, never in a transaction
 *   $outbox->code(...)                           a one-time code, sent at once; its text is kept only on a developer PC
 *
 * Nothing here says "sent": only MessageDelivery does, after a service took the message.
 */
final class Outbox
{
    public function __construct(
        private readonly MessageDelivery $delivery,
        private readonly NoticeKeys $keys,
        private readonly Pots $pots,
        private readonly SmsSender $sms,
        private readonly SmsBrake $brake,
        private readonly Clock $clock,
    ) {}

    /** @return string|null the id of the row; null: this was told before (the key `once`), nothing is written */
    public function sms(OutgoingSms $sms): ?string
    {
        return DB::transaction(function () use ($sms): ?string {
            $id = $this->write($sms);
            if ($id !== null) {
                self::tell($id, $sms->pot ?? Pot::Normal, $this->secondsUntil($sms));
            }

            return $id;
        });
    }

    /** News that must arrive and whose SMS the office has switched off: a row that says so, for FollowUps. No text, nothing leaves. */
    public function smsSwitchedOff(OutgoingSms $sms): void
    {
        DB::transaction(fn (): ?string => $this->write($sms, ['status' => MessageState::Skipped->value, 'reason' => SmsByNotice::OFF, 'body_enc' => null, 'to_enc' => null, 'due_at' => null]));
    }

    /** A mail to the address this login has when it leaves; its text in the row begins with the line of the subject. */
    public function mail(OutgoingMail $mail): ?string
    {
        return DB::transaction(function () use ($mail): ?string {
            $id = $this->insert($mail->once, [
                'channel' => NotifyChannel::Email->value, 'template_key' => $mail->templateKey, 'template_version' => $mail->templateVersion,
                'circle' => $mail->circle->value, 'user_id' => $mail->userId, 'person_id' => $mail->personId,
                'about_type' => $mail->about?->type, 'about_id' => $mail->about?->id,
                'notification_id' => $mail->notificationId, 'notification_at' => $mail->notificationAt,
                'body_enc' => MailSender::together($mail->subject, $mail->body), 'valid_until' => $mail->validUntil,
            ]);
            if ($id !== null) {
                self::tell($id, Pot::Normal);
            }

            return $id;
        });
    }

    /** `Skipped` also when it was told before. Only MessageState::handedOver() means that the person can have it. */
    public function smsNow(OutgoingSms $sms): MessageState
    {
        $id = DB::transaction(fn (): ?string => $this->write($sms));
        if ($id === null) {
            return MessageState::Skipped;
        }
        $this->delivery->run($id);

        return MessageState::from((string) MessageLog::query()->whereKey($id)->value('status'));
    }

    /**
     * Sends a one-time code now (decision 6). The row is written before the service is asked, as for every message.
     *
     * @param  string  $key  the id of the request for a code (uuid): a second run of the same job finds what the first one did
     * @param  bool  $knownDevice  a device this login signed in with before: an empty pot does not refuse it
     */
    public function code(#[SensitiveParameter] string $phone, #[SensitiveParameter] string $text, string $templateKey, Pot $pot, string $key, bool $knownDevice = false): MessageState
    {
        $taken = DB::transaction(function () use ($phone, $text, $templateKey, $pot, $key, $knownDevice): ?TakenMessage {
            $service = $this->sms->serviceFor($phone);
            $parts = SmsLength::parts($text);
            // A code whose first try was refused has paid already.
            $isPaid = $this->lastAbout(new MessageAbout('code', $key), $phone)?->parts !== null;
            $reason = match (true) {
                $service === null => 'no_service',
                $service === SmsSender::SAMPLE => $service,
                ! $isPaid && ! $this->pots->take($pot, $parts, $knownDevice) => 'day_limit',
                default => null,
            };

            $now = $this->clock->now();
            $row = $this->rowToNumber($phone, $templateKey, $pot, [
                'about_type' => 'code', 'about_id' => $key,
                'body_enc' => $this->sms->mayPractise() ? $text : null,
                'reason' => $reason,
            ] + ($reason !== null ? ['status' => MessageState::Skipped->value] : [
                'status' => MessageState::Sending->value, 'provider' => $service, 'parts' => $parts,
                'claimed_at' => $now, 'due_at' => $now->addSeconds($pot->lookAfterSeconds()),
            ]));

            return $reason === null ? new TakenMessage($row->id, NotifyChannel::Sms, (string) $service, $now, $phone, $text) : null;
        });

        if ($taken === null) {
            return MessageState::Skipped;
        }
        // A code never waits; it is counted, so the ordinary messages of this second give way.
        $this->brake->secondsToWait($pot);

        return $this->delivery->write($taken, $this->delivery->send($taken));
    }

    /** A code that was not made, with the reason: the message log shows that somebody asked for it. */
    public function codeNotMade(#[SensitiveParameter] string $phone, string $templateKey, Pot $pot, string $key, string $reason): void
    {
        DB::transaction(function () use ($phone, $templateKey, $pot, $key, $reason): void {
            $this->rowToNumber($phone, $templateKey, $pot, ['about_type' => 'code', 'about_id' => $key, 'status' => MessageState::Skipped->value, 'reason' => $reason]);
            if ($reason === 'day_limit') {
                $this->pots->countRefused($pot);
            }
        });
    }

    /** Did this number get, or perhaps get, a code from this pot since then? */
    public function hasCodeSince(#[SensitiveParameter] string $phone, Pot $pot, CarbonImmutable $since): bool
    {
        return MessageLog::query()
            ->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
            ->where('created_at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->where('pot', $pot->value)
            ->whereIn('status', [MessageState::Sending->value, MessageState::Unknown->value, MessageState::Sent->value, MessageState::Delivered->value, MessageState::Logged->value])
            ->exists();
    }

    /**
     * A number asked for more codes than a day allows (decision 6). One row a day and number, so the admins see it in the message
     * log: a stranger who keeps typing it, or an owner who needs help. It says nothing of an account, and nothing was read about one.
     */
    public function numberLimitReached(#[SensitiveParameter] string $phone, Pot $pot): void
    {
        DB::transaction(function () use ($phone, $pot): void {
            $key = $this->keys->claim("otp.number_limit:{$phone}:".DhakaTime::date($this->clock->now()));
            if ($key !== null) {
                $this->rowToNumber($phone, 'otp.number_limit', $pot, ['once_key' => $key, 'status' => MessageState::Skipped->value, 'reason' => 'number_limit']);
            }
        });
    }

    /**
     * A step that needed these messages has dealt with their end: the next run of it writes new ones.
     *
     * @param  list<string>  $ids
     */
    public function followedUp(array $ids): void
    {
        $now = $this->clock->now();
        foreach (MessageLog::query()->whereIn('id', $ids)->whereNull('followed_up_at')->orderBy('id')->lockForUpdate()->get() as $row) {
            $row->followed_up_at = $now;
            $row->updated_at = $now;
            $row->saveExactly();
        }
    }

    /** The newest message about this thing to this number, or to this login: what became of the last run. */
    public function lastAbout(MessageAbout $about, #[SensitiveParameter] ?string $phone = null, ?string $userId = null, ?string $templateKey = null): ?MessageLog
    {
        return MessageLog::query()
            ->when($phone !== null, fn (Builder $rows) => $rows->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, (string) $phone))))
            ->when($userId !== null, fn (Builder $rows) => $rows->where('user_id', $userId))
            ->when($templateKey !== null, fn (Builder $rows) => $rows->where('template_key', $templateKey))
            ->where('about_type', $about->type)->where('about_id', $about->id)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** Tells a worker, after the commit. When the queue is away, the job of every minute finds the row. */
    public static function tell(string $id, Pot $pot, int $seconds = 0): void
    {
        DB::afterCommit(fn () => rescue(function () use ($id, $pot, $seconds): void {
            $job = SendMessage::dispatch($id)->delay($seconds > 0 ? $seconds : null);
            // Each name written out: tests/Architecture/QueuesTest.php checks that a Horizon supervisor reads it.
            $pot->queue() === QueueName::Messages ? $job->onQueue(QueueName::Messages) : $job->onQueue(QueueName::Critical);
        }));
    }

    /** @param  array<string, mixed>  $values */
    private function rowToNumber(#[SensitiveParameter] string $phone, string $templateKey, Pot $pot, array $values): MessageLog
    {
        $now = $this->clock->now();

        return MessageLog::query()->create($values + [
            'channel' => NotifyChannel::Sms->value, 'template_key' => $templateKey, 'pot' => $pot->value, 'circle' => Circle::Number->value,
            'to_hash' => BlindIndex::of(BlindIndex::PHONE, $phone), 'to_masked' => BdPhone::mask($phone),
            'provider' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @param  array<string, mixed>  $instead */
    private function write(OutgoingSms $sms, array $instead = []): ?string
    {
        $now = $this->clock->now();

        return $this->insert($sms->once, $instead + [
            'channel' => NotifyChannel::Sms->value,
            'template_key' => $sms->templateKey,
            'template_version' => $sms->templateVersion,
            'pot' => ($sms->pot ?? Pot::Normal)->value,
            'circle' => $sms->circle->value,
            'user_id' => $sms->userId,
            'person_id' => $sms->personId,
            'about_type' => $sms->about?->type,
            'about_id' => $sms->about?->id,
            'notification_id' => $sms->notificationId,
            'notification_at' => $sms->notificationAt,
            'to_hash' => $sms->number === null ? null : BlindIndex::of(BlindIndex::PHONE, $sms->number),
            'to_masked' => $sms->number === null ? null : BdPhone::mask($sms->number),
            'to_enc' => $sms->number,
            'body_enc' => $sms->body,
            'due_at' => $sms->notBefore !== null && $sms->notBefore->greaterThan($now) ? $sms->notBefore : $now,
            'valid_until' => $sms->validUntil,
            'must_arrive' => $sms->mustArrive,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return string|null null: this was told before
     */
    private function insert(?string $once, array $values): ?string
    {
        $key = $once === null ? null : $this->keys->claim($once);
        if ($once !== null && $key === null) {
            return null;
        }
        $now = $this->clock->now();

        return MessageLog::query()->create($values + [
            'once_key' => $key, 'pot' => Pot::Normal->value, 'provider' => null, 'status' => MessageState::Queued->value,
            'due_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->id;
    }

    /** Its job starts at that second, not with the job of the next minute (decision 3). */
    private function secondsUntil(OutgoingSms $sms): int
    {
        return $sms->notBefore === null ? 0 : max(0, (int) ceil($this->clock->now()->diffInSeconds($sms->notBefore)));
    }
}
