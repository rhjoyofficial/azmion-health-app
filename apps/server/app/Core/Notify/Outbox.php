<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsHandover;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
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
        private readonly SmsHandover $sms,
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
                $service === SmsHandover::SAMPLE => $service,
                ! $isPaid && ! $this->pots->take($pot, $parts, $knownDevice) => 'day_limit',
                default => null,
            };

            $now = $this->clock->now();
            $row = MessageLog::query()->create([
                'channel' => NotifyChannel::Sms->value, 'template_key' => $templateKey, 'pot' => $pot->value, 'circle' => Circle::Number->value,
                'about_type' => 'code', 'about_id' => $key,
                'to_hash' => BlindIndex::of(BlindIndex::PHONE, $phone), 'to_masked' => BdPhone::mask($phone),
                'body_enc' => $this->sms->mayPractise() ? $text : null,
                'reason' => $reason, 'created_at' => $now, 'updated_at' => $now,
            ] + ($reason !== null ? ['status' => MessageState::Skipped->value, 'provider' => null] : [
                'status' => MessageState::Sending->value, 'provider' => $service, 'parts' => $parts,
                'claimed_at' => $now, 'due_at' => $now->addSeconds($pot->lookAfterSeconds()),
            ]));

            return $reason === null ? new TakenMessage($row->id, NotifyChannel::Sms, (string) $service, $now, $phone, $text) : null;
        });

        return $taken === null ? MessageState::Skipped : $this->delivery->write($taken, $this->delivery->send($taken));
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
        DB::afterCommit(fn () => rescue(fn () => SendMessage::dispatch($id)->onQueue($pot->queue())->delay($seconds > 0 ? $seconds : null)));
    }

    private function write(OutgoingSms $sms): ?string
    {
        $key = $sms->once === null ? null : $this->keys->claim($sms->once);
        if ($sms->once !== null && $key === null) {
            return null;
        }

        $now = $this->clock->now();

        return MessageLog::query()->create([
            'channel' => NotifyChannel::Sms->value,
            'template_key' => $sms->templateKey,
            'template_version' => $sms->templateVersion,
            'pot' => ($sms->pot ?? Pot::Normal)->value,
            'circle' => ($sms->circle ?? Circle::Login)->value,
            'user_id' => $sms->userId,
            'person_id' => $sms->personId,
            'about_type' => $sms->about?->type,
            'about_id' => $sms->about?->id,
            'once_key' => $key,
            'notification_id' => $sms->notificationId,
            'notification_at' => $sms->notificationAt,
            'to_hash' => $sms->number === null ? null : BlindIndex::of(BlindIndex::PHONE, $sms->number),
            'to_masked' => $sms->number === null ? null : BdPhone::mask($sms->number),
            'to_enc' => $sms->number,
            'body_enc' => $sms->body,
            'provider' => null,
            'status' => MessageState::Queued->value,
            'due_at' => $sms->notBefore !== null && $sms->notBefore->greaterThan($now) ? $sms->notBefore : $now,
            'valid_until' => $sms->validUntil,
            'must_arrive' => $sms->mustArrive,
            'created_at' => $now,
            'updated_at' => $now,
        ])->id;
    }

    /** Its job starts at that second, not with the job of the next minute (decision 3). */
    private function secondsUntil(OutgoingSms $sms): int
    {
        return $sms->notBefore === null ? 0 : max(0, (int) ceil($this->clock->now()->diffInSeconds($sms->notBefore)));
    }
}
