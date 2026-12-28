<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\Jobs\LookAfterMessage;
use App\Core\Notify\Mail\MailSender;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\LogOnlySmsGateway;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsMessage;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One message, sent once (plan-WP-15 decision 2): take, send, write. Two short transactions, and between them, with nothing
 * locked, the question to the service.
 *
 * - take() is where every "may it still go?" is asked. One worker wins the row; the other gets null.
 * - send() asks the service. Silence is an answer too: `unknown`.
 * - write() writes the answer, only for the try it belongs to.
 *
 * A worker may die after any of them. The row then says `sending` until `due_at`; after that lookAfter() asks the service what
 * became of it, and when it cannot tell, the row is `unknown`. An unknown message is not sent again, except the pots of
 * Pot::mayGoAgainAfterUnknown(), once; the database holds that rule as well.
 */
final class MessageDelivery
{
    /** Seconds before the second, third and fourth try, each after a clear "no". */
    private const array TRY_AGAIN_AFTER = [30, 120, 600];

    /** Nobody wants the message of yesterday: after a stop of a day, or a backup that was restored, nothing old goes out. */
    private const int WORTH_HOURS = 24;

    private const int WAITS_DAYS = 7;

    public function __construct(
        private readonly SmsSender $sms,
        private readonly MailSender $mail,
        private readonly Pots $pots,
        private readonly AskAgain $askAgain,
        private readonly NoticeKeys $keys,
        private readonly QuietHours $quiet,
        private readonly SmsBrake $brake,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @param  bool  $again  the second try of a message nobody knows about */
    public function run(string $id, bool $again = false): void
    {
        if ($this->isTooFast($id, $again)) {
            return;
        }
        $taken = $this->take($id, $again);
        if ($taken !== null) {
            $this->write($taken, $this->send($taken));
        }
    }

    /** Null: it is not due, somebody else has it, it has ended, or it ends here because it may not go any more. */
    public function take(string $id, bool $again = false): ?TakenMessage
    {
        return DB::transaction(function () use ($id, $again): ?TakenMessage {
            $row = MessageLog::query()->whereKey($id)->lockForUpdate()->first();
            if ($row === null || ! ($again ? $this->mayGoAgain($row) : in_array($row->status, ['queued', 'waiting'], true)) || $row->due_at?->greaterThan($this->clock->now())) {
                return null;
            }
            if ($this->isLate($row)) {
                // Ended, it would keep the login and the text until its days are over.
                MessageLog::query()->exactly($row->id, $row->createdAtText())->delete();

                return null;
            }

            $gone = $this->reasonNotToSend($row);
            if ($gone === 'not_true_any_more' && $row->once_key !== null) {
                // Somebody may be making it true again just now, and heard "told before".
                $this->keys->hold($row->once_key);
                $gone = $this->reasonNotToSend($row);
            }
            if ($gone !== null) {
                return $this->end($row, $gone);
            }
            $until = $this->heldUntil($row);
            if ($until !== null) {
                // Too late in the morning is too late now. No job of its own: the job of every minute finds it.
                return $row->valid_until?->lessThanOrEqualTo($until) === true ? $this->end($row, 'too_late') : $this->hold($row, $until);
            }
            if ($this->isOverPersonLimit($row)) {
                return $this->end($row, 'person_limit');
            }
            $address = (string) $this->addressOf($row);
            $service = self::isMail($row) ? $this->mail->serviceFor((string) $row->user_id, $row->person_id) : $this->sms->serviceFor($address, $row->person_id);
            if ($service === null || $service === SmsSender::SAMPLE) {
                return $this->end($row, $service ?? 'no_service');
            }

            // Last, because every other message of this pot waits from here to the commit. One message pays once, however often
            // it is refused; a second try after silence pays again, because it may be a second SMS.
            $parts = self::isMail($row) ? null : SmsLength::parts((string) $row->body_enc);
            if ($parts !== null && ($row->parts === null || $again) && ! $this->pots->take($this->potOf($row), $parts, NoticeRules::goesInAnyCase($row->template_key))) {
                return $this->end($row, 'day_limit');
            }

            return $this->claim($row, $service, $address, $parts, $again);
        }, 3);
    }

    /** Asks the service. No row is locked and no transaction is open here. */
    public function send(TakenMessage $taken): SmsAnswer
    {
        return $taken->channel === NotifyChannel::Email
            ? $this->mail->send($taken->service, $taken->address, $taken->body, $taken->id)
            : $this->sms->send($taken->service, new SmsMessage($taken->address, $taken->body, $taken->id));
    }

    /**
     * Writes what the service said, unless the row belongs to a later try or has ended. Nobody is told: a step that waits for
     * "sent" reads this row (Outbox::lastAbout), so a worker that dies here loses nothing.
     */
    public function write(TakenMessage $taken, SmsAnswer $answer): MessageState
    {
        return DB::transaction(function () use ($taken, $answer): MessageState {
            $row = MessageLog::query()->whereKey($taken->id)->lockForUpdate()->first();
            if ($row === null) {
                return MessageState::Skipped;
            }
            if (! in_array($row->status, ['sending', 'unknown'], true) || ! $row->claimed_at?->equalTo($taken->claimedAt)) {
                return MessageState::from($row->status);
            }

            match ($answer->kind) {
                'accepted' => $this->accepted($row, $answer),
                'refused' => $this->refused($row, (string) $answer->word),
                'later' => $this->later($row, $answer->seconds),
                // Silence: due_at stays, so the service is asked once what became of it.
                default => $row->status = MessageState::Unknown->value,
            };
            $this->save($row);

            return MessageState::from($row->status);
        }, 3);
    }

    /** The worker that took it has not come back, or the service was silent: ask it, else say `unknown`, else try once more. */
    public function lookAfter(string $id): void
    {
        $row = MessageLog::query()->whereKey($id)->first();
        if ($row === null || ! $this->isOverdue($row)) {
            return;
        }

        $taken = TakenMessage::ofRow($row);
        $answer = self::isMail($row) ? null : $this->sms->ask($taken->service, $id);
        // "It never went out" about a row that is unknown already: where a second try is allowed, that is the better answer.
        if ($answer !== null && ! ($answer->kind === 'refused' && $this->mayGoAgain($row))) {
            $this->write($taken, $answer);

            return;
        }

        $this->giveUp($id);
        $this->run($id, again: true);
    }

    /** Nobody can say any more whether it went out. */
    public function giveUp(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $row = MessageLog::query()->whereKey($id)->lockForUpdate()->first();
            if ($row === null || ! $this->isOverdue($row)) {
                return;
            }
            $row->status = MessageState::Unknown->value;
            if (! $this->mayGoAgain($row)) {
                $this->close($row);
            }
            $this->save($row);
        }, 3);
    }

    private function isOverdue(MessageLog $row): bool
    {
        return in_array($row->status, ['sending', 'unknown'], true) && $row->due_at !== null && $row->due_at->lessThanOrEqualTo($this->clock->now());
    }

    private function mayGoAgain(MessageLog $row): bool
    {
        return $row->status === MessageState::Unknown->value && $row->due_at !== null && $row->again_after_unknown === 0 && $this->potOf($row)->mayGoAgainAfterUnknown();
    }

    /**
     * Written while its login was erased, and committed after it: an erasure takes the login out of every row it finds. The last word,
     * "Your account is deleted", is written without a login, so it is never late (LateRows has the same question for every night).
     */
    private function isLate(MessageLog $row): bool
    {
        return $row->user_id !== null && DB::table('users')->where('id', $row->user_id)->where('status', 'erased')->exists();
    }

    /** The questions about the message and its receiver; the service and the pot come after them. */
    private function reasonNotToSend(MessageLog $row): ?string
    {
        $until = $row->valid_until ?? $row->created_at->addHours(self::WORTH_HOURS);
        if ($until->lessThanOrEqualTo($this->clock->now())) {
            return 'too_late';
        }
        // An erasure between writing and taking, or between two tries.
        if ($this->isEmptied($row)) {
            return 'no_text';
        }

        $gone = $this->askAgain->reasonNotToSend($row);
        if ($gone !== null) {
            return $gone;
        }

        $address = $this->addressOf($row);
        if ($address === null) {
            return self::isMail($row) ? 'no_address' : 'no_number';
        }
        // It was on its way to one number already: a second one, perhaps of somebody else by now, never gets it.
        if ($row->claimed_at !== null && ! hash_equals((string) $row->to_hash, self::hashOf($row, $address))) {
            return self::isMail($row) ? 'address_changed' : 'number_changed';
        }

        return null;
    }

    /** Asked before the row is taken, so nobody waits in a transaction. Only an ordinary message is told to come later. */
    private function isTooFast(string $id, bool $again): bool
    {
        $row = MessageLog::query()->whereKey($id)->whereIn('status', $again ? ['unknown'] : ['queued', 'waiting'])->first(['id', 'channel', 'pot', 'status', 'due_at']);
        if ($row === null || self::isMail($row) || $row->due_at?->greaterThan($this->clock->now())) {
            return false;
        }
        $pot = $this->potOf($row);
        $seconds = $this->brake->secondsToWait($pot);
        if ($seconds === 0) {
            return false;
        }
        $now = $this->clock->now();
        MessageLog::query()->whereKey($id)->where('status', $row->status)->toBase()
            ->update(['due_at' => $now->addSeconds($seconds)->format('Y-m-d H:i:s.uP'), 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
        Outbox::tell($id, $pot, $seconds + 1);

        return true;
    }

    /** The end of the quiet hours, when this text waits for it. */
    private function heldUntil(MessageLog $row): ?CarbonImmutable
    {
        $night = self::isMail($row) ? NoticeNight::Goes : NoticeRules::night($row);
        $end = $night === NoticeNight::Goes ? null : $this->quiet->endsAt($this->clock->now());
        if ($end === null || ($night === NoticeNight::GoesForTheMorning && $row->valid_until?->lessThan(DhakaTime::dayStart($end)->addHours(12)))) {
            return null;
        }

        return $end;
    }

    /**
     * So many SMS an hour and a day for one login (`sms.per_person`, decision 6). Everything that may have arrived counts; what a
     * person must get in any case is counted and goes. Two workers of the same moment can make it one more.
     */
    private function isOverPersonLimit(MessageLog $row): bool
    {
        $pot = $this->potOf($row);
        if ($row->user_id === null || self::isMail($row) || ! in_array($pot, [Pot::Normal, Pot::Urgent], true) || NoticeRules::goesInAnyCase($row->template_key)) {
            return false;
        }
        $limits = $this->settings->json('sms.per_person');
        $hours = $pot === Pot::Normal ? [1 => $limits['normal_hour'], 24 => $limits['normal_day']] : [1 => $limits['urgent_hour']];
        foreach ($hours as $hour => $most) {
            $since = $this->clock->now()->subHours($hour);
            $sent = MessageLog::query()->where('user_id', $row->user_id)->where('channel', $row->channel)->where('pot', $pot->value)->where('id', '<>', $row->id)
                ->whereIn('status', ['sending', 'unknown', 'sent', 'delivered', 'logged'])
                // A row may wait some days before it leaves; the day it was written only keeps the search small.
                ->where('created_at', '>', $since->subDays(self::WAITS_DAYS)->format('Y-m-d H:i:s.uP'))
                ->where('claimed_at', '>', $since->format('Y-m-d H:i:s.uP'))->count();
            if ($sent >= $most) {
                return true;
            }
        }

        return false;
    }

    private function hold(MessageLog $row, CarbonImmutable $until): null
    {
        $row->status = MessageState::Waiting->value;
        $row->due_at = $until;
        $this->save($row);

        return null;
    }

    private function addressOf(MessageLog $row): ?string
    {
        $user = $row->circle === Circle::Number->value ? null : User::query()->find($row->user_id);
        $address = match (true) {
            self::isMail($row) => trim((string) $user?->getAttribute('email')),
            $row->circle === Circle::Number->value => $row->to_enc,
            default => $user?->phone_enc,
        };

        return is_string($address) && $address !== '' ? $address : null;
    }

    private function claim(MessageLog $row, string $service, string $address, ?int $parts, bool $again): TakenMessage
    {
        if ($again) {
            // Two steps, because the database counts the second try where it leaves `unknown`.
            $row->status = MessageState::Queued->value;
            $row->again_after_unknown = 1;
            $this->save($row);
        }

        $now = $this->clock->now();
        $pot = $this->potOf($row);
        $row->fill([
            'status' => MessageState::Sending->value,
            'reason' => null,
            'provider' => $service,
            'to_hash' => self::hashOf($row, $address),
            'to_masked' => self::isMail($row) ? MailSender::mask($address) : BdPhone::mask($address),
            'parts' => $parts,
            'claimed_at' => $now,
            'due_at' => $now->addSeconds($pot->lookAfterSeconds()),
        ]);
        $this->save($row);

        if ($pot->mayGoAgainAfterUnknown()) {
            $id = $row->id;
            // One second more than due_at: a queue counts in whole seconds, and a job that comes too early finds nothing to do.
            DB::afterCommit(fn () => rescue(fn () => LookAfterMessage::dispatch($id)->delay($pot->lookAfterSeconds() + 1)));
        }

        return new TakenMessage($row->id, NotifyChannel::from($row->channel), $service, $now, $address, (string) $row->body_enc);
    }

    private function accepted(MessageLog $row, SmsAnswer $answer): void
    {
        $row->status = $row->provider === LogOnlySmsGateway::NAME ? MessageState::Logged->value : MessageState::Sent->value;
        $row->sent_at = $this->clock->now();
        $row->provider_ref = $answer->number === null ? null : mb_substr($answer->number, 0, 200);
        $row->parts = $answer->parts === null ? $row->parts : max(1, min(10, $answer->parts));
        $row->reason = null;
        $this->close($row);
    }

    private function refused(MessageLog $row, string $word): void
    {
        $row->attempts++;
        $wait = self::TRY_AGAIN_AFTER[$row->attempts - 1] ?? null;
        // A code is not tried again here: DeliverCode makes a new one. An unknown row that hears "no" at last has ended.
        if ($wait === null || $this->potOf($row)->isCode() || $row->status === MessageState::Unknown->value) {
            $this->fail($row, $word);
        } else {
            $this->wait($row, $wait);
        }
    }

    private function later(MessageLog $row, int $seconds): void
    {
        if ($this->potOf($row)->isCode()) {
            $this->fail($row, 'too_fast');
        } elseif ($row->status === MessageState::Sending->value) {
            $this->wait($row, $seconds);
        }
    }

    private function fail(MessageLog $row, string $word): void
    {
        $row->status = MessageState::Failed->value;
        $row->reason = $word;
        $this->close($row);
    }

    /** Another try, unless an erasure has emptied the row while the service was asked: then this was the last one. */
    private function wait(MessageLog $row, int $seconds): void
    {
        if ($this->isEmptied($row)) {
            $this->fail($row, 'erased');

            return;
        }
        $row->status = MessageState::Waiting->value;
        $row->due_at = $this->clock->now()->addSeconds($seconds);
        Outbox::tell($row->id, $this->potOf($row), $seconds + 1);
    }

    /** It may not go. A row that is unknown stays so, with the word: the first try may still have reached the person. */
    private function end(MessageLog $row, string $word): null
    {
        if ($row->status !== MessageState::Unknown->value) {
            $row->status = MessageState::Skipped->value;
            // When it becomes true again, it may be told again. Not after silence: then it may have been told.
            if ($word === 'not_true_any_more' && $row->once_key !== null && $row->again_after_unknown === 0) {
                $this->keys->free($row->once_key);
            }
            $word = $row->again_after_unknown > 0 ? "after_unknown_{$word}" : $word;
        }
        $row->reason = $word;
        $this->close($row);
        $this->save($row);

        return null;
    }

    /** Nothing more will happen to it: the number of somebody who is no login goes, and the text of somebody who was erased. */
    private function close(MessageLog $row): void
    {
        $row->due_at = null;
        $row->to_enc = null;
        if ($row->status !== MessageState::Logged->value && NoticeRules::isLastWord($row)) {
            $row->body_enc = null;
        }
    }

    private function isEmptied(MessageLog $row): bool
    {
        return ($row->body_enc ?? '') === '';
    }

    private function save(MessageLog $row): void
    {
        $row->updated_at = $this->clock->now();
        $row->saveExactly();
    }

    /** A mail has no parts, no pot, no quiet hours and no count per login: it costs nothing and wakes nobody. */
    private static function isMail(MessageLog $row): bool
    {
        return $row->channel === NotifyChannel::Email->value;
    }

    private static function hashOf(MessageLog $row, string $address): string
    {
        return self::isMail($row) ? BlindIndex::of(BlindIndex::MAIL, mb_strtolower($address)) : BlindIndex::of(BlindIndex::PHONE, $address);
    }

    private function potOf(MessageLog $row): Pot
    {
        return Pot::from($row->pot);
    }
}
