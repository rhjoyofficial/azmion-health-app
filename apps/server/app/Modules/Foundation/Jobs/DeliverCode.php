<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\SignInGates;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageState;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Core\Notify\SmsLength;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\BrandTheme;
use App\Models\User;
use App\Modules\Foundation\Models\AuthEvent;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\OtpHasher;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SendOtpJob of spec/01 section 7 (3 tries, backoff 5, 30, 60 s; `critical` queue). Queued by RequestCode on every
 * request; HERE the account is looked up and the code is written only when the plan says so (decisions 6, 7, R1, R3):
 *
 * | asked (per surface)        | code written when                                          | stored purpose       |
 * | patient sign-in / sign-up  | always (sign-up is open; a locked or closed account too)   | sign_in if a patient account holds the number, else sign_up |
 * | staff sign-in              | an ACTIVE account of the surface's kinds holds the number  | staff_sign_in        |
 * | new_device                 | an active account of the surface's kinds                   | new_device           |
 * | pin_reset                  | patient side: always. An active patient account gets the real code by SMS; any other number gets a stand-in row that no code can match and no SMS (verifier round 2, N1). Never on staff surfaces (R1) | pin_reset |
 * | phone_change_old           | the signed-in active account holds this number             | phone_change_old     |
 * | phone_change_new           | the signed-in account is active (the number is the new one) | phone_change_new    |
 * | phone_move_new             | always, for any number (plan-WP-08 decision 37)            | phone_move_new       |
 * | assist_session             | always; the real code only to an active patient account, any other number gets a stand-in row (plan-WP-24 decision 20) | assist_session |
 * | sign_up of a health worker | always; the real code to an active patient account and to a number that may register, any other number gets a stand-in row (plan-WP-24 decision 27) | sign_up |
 * | doctor_sign_up             | no account of the surface's kinds, in any status, holds the number (plan-WP-11 decision 5) | doctor_sign_up |
 *
 * The row names the surface's audience (departure B-A2): VerifyCode passes it only on a surface of that audience.
 * Writing a code voids the older live codes of the same phone, audience and purpose family (`code_voided` event, R26), in one
 * transaction with the new row; then the text "Your Dorodi code is ..." goes to the Outbox. Encrypted on the queue:
 * the payload holds the full phone number.
 *
 * Another try only after a clear "no" of the SMS service, with a new code (plan-WP-15 decision 2). When nobody knows whether the
 * code went out, also because the worker died, it is kept: a new one would end the one that may be on its way.
 *
 * No SMS from an empty pot, and from 80 % of the pot of the new numbers only one an hour for each of them (decision 6). The code
 * the person has then goes on as if it were new, and without one a stand-in row is written: the next step must not tell who
 * got no code, because that tells whose number has a login.
 *
 * The stand-in row of a forgot-PIN request (B-N1): VerifyCode shows the tries left on the patient side whenever a live
 * code row exists, so a row must exist for every number, or the wrong-code answer tells who has an account. The
 * stand-in is an ordinary `pin_reset` row whose hash is made from 32 random bytes, not from 6 digits: VerifyCode
 * compares only 6-digit input, so nothing typed can ever match it. It counts wrong tries, is voided at the limit and
 * expires exactly like a real one, and nothing is sent to the number.
 */
final class DeliverCode implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30, 60];

    private const int LIVES = 3;

    /** Letters of a name in a text, so that it stays within three parts. */
    private const int LONGEST_NAME = 30;

    private const array TEXT = [
        'en' => 'Your {brand} code is {code}. It works for {m} minutes. Never share it.',
        'bn' => 'আপনার {brand} কোড {code}। এটি {m} মিনিট কাজ করবে। কাউকে জানাবেন না।',
    ];

    /** plan-WP-24 decision 22: it says who asks, and that nobody on the telephone may have it. */
    private const array ASSIST_TEXT = [
        'en' => '{name} of {brand} wants to help you. Tell your code {code} only to {name} next to you, never by phone. It works for {m} minutes.',
        'bn' => '{brand}: {name} আপনাকে সাহায্য করতে চান। কোড {code} শুধু পাশে থাকা {name}-কে বলুন, ফোনে কাউকে নয়। {m} মিনিট চলবে।',
    ];

    /** plan-WP-24 decision 27: the code is also the yes to the texts on the screen of the worker, so it says what it is for. */
    private const array REGISTER_TEXT = [
        'en' => '{name} of {brand} wants to register you. Read the terms, then tell code {code} only to {name} next to you, not by phone. {m} minutes.',
        'bn' => '{brand}: {name} আপনাকে নিবন্ধন করতে চান। আগে শর্ত পড়ুন। কোড {code} শুধু পাশে থাকা {name}-কে বলুন, ফোনে কাউকে নয়। {m} মিনিট চলবে।',
    ];

    /** The number has an account: the person beside the worker joins the family of its holder. */
    private const array FAMILY_TEXT = [
        'en' => '{name} of {brand} wants to add a person to your family. Read the terms, then tell code {code} only to {name} next to you, not by phone. {m} minutes.',
        'bn' => '{brand}: {name} আপনার পরিবারে একজনকে যোগ করতে চান। আগে শর্ত পড়ুন। কোড {code} শুধু পাশে থাকা {name}-কে বলুন, ফোনে কাউকে নয়। {m} মিনিট চলবে।',
    ];

    /** plan-WP-24 decision 25: reading this code out is the yes to the consult. */
    private const array CONSENT_TEXT = [
        'en' => '{name} of {brand} asks for your yes to the consult. Hear the text first, then tell code {code} only to {name} next to you, not by phone. {m} minutes.',
        'bn' => '{brand}: ডাক্তারের পরামর্শে আপনার সম্মতি চান {name}। আগে লেখাটি শুনুন। কোড {code} শুধু পাশে থাকা {name}-কে বলুন, ফোনে কাউকে নয়। {m} মিনিট চলবে।',
    ];

    public function __construct(
        public readonly string $phone,
        public readonly CodePurpose $purpose,
        public readonly Surface $surface,
        public readonly string $locale,
        public readonly ?string $userId,
        // Null in a job that the version before WP-15 queued.
        public readonly ?string $key = null,
        public readonly ?bool $isKnownDevice = null,
        // The health worker who asks for somebody beside them (plan-WP-24 decision 20). Unset in a job that an older version queued.
        public readonly ?string $askedByUserId = null,
        // The consult and the text a consent_proof is a yes to (plan-WP-24 decision 25). Unset in an older job as well.
        public readonly ?string $asksFor = null,
    ) {
        $this->onQueue(QueueName::Critical);
    }

    public function handle(OtpHasher $hasher, Outbox $outbox, Pots $pots, SettingsService $settings, Clock $clock): void
    {
        $key = $this->key ?? (string) Str::uuid7();
        $last = $outbox->lastAbout(new MessageAbout('code', $key), $this->phone);
        if ($last !== null && $last->status !== MessageState::Failed->value) {
            return;
        }

        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $this->phone);
        [$stored, $accountId, $standIn] = $this->decide($phoneHash);
        if ($stored === null) {
            return;
        }

        $minutes = $settings->int('otp.valid_minutes');
        $code = $hasher->generate();
        $asksFor = match (true) {
            $stored === CodePurpose::ConsentProof => $this->asksFor ?? null,
            $stored === CodePurpose::SignUp && $this->askedBy() !== null => $this->isOfActivePatient($phoneHash) ? 'family' : 'register',
            default => null,
        };
        $text = $this->text($asksFor, $code, $minutes);
        $pot = $this->pot($stored, $phoneHash);
        $template = 'otp.'.$stored->value;
        // A second try was let through, and paid, by the first one.
        $refused = $standIn || $last !== null ? null : $this->refusal($outbox, $pots, $clock, $pot, SmsLength::parts($text));

        if ($refused !== null) {
            $this->keepOrStandIn($hasher, $clock, $phoneHash, $stored, $accountId, $minutes, $asksFor);
            $outbox->codeNotMade($this->phone, $template, $pot, $key, $refused);

            return;
        }

        $this->replace($hasher, $clock, $phoneHash, $stored, $accountId, $minutes, $standIn ? bin2hex(random_bytes(32)) : $code, $asksFor);
        if ($standIn) {
            return;
        }

        $state = $outbox->code($this->phone, $text, $template, $pot, $key, $this->mayExceed());
        if ($state === MessageState::Failed && $this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1]);
        }
    }

    /** Only the message log shows which pot it was; whoever asked is told nothing. */
    private function pot(CodePurpose $stored, string $phoneHash): Pot
    {
        return $stored->pot($this->surface, ($stored->isForSomebodyElse() || $this->askedBy() !== null)
            && $this->isOfActivePatient($phoneHash));
    }

    private function isOfActivePatient(string $phoneHash): bool
    {
        return User::query()->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', 'patient')->where('status', 'active')->exists();
    }

    private function askedBy(): ?string
    {
        return $this->askedByUserId ?? null;
    }

    /** Unset, not null, in a job that the version before WP-15 queued. */
    private function mayExceed(): bool
    {
        return ($this->isKnownDevice ?? null) === true;
    }

    private function refusal(Outbox $outbox, Pots $pots, Clock $clock, Pot $pot, int $parts): ?string
    {
        return match (true) {
            $this->mayExceed() => null,
            ! $pots->hasRoom($pot, $parts) => 'day_limit',
            $pot === Pot::CodeNew && $pots->isNearlyFull($pot) && $outbox->hasCodeSince($this->phone, $pot, $clock->now()->subHour()) => 'person_limit',
            default => null,
        };
    }

    /**
     * The live code gets the time and the tries of a new one; without a live code a stand-in is written. A code lives three
     * lives at most: past that a stand-in takes its place, so a secret cannot be kept alive by asking again. Every number meets
     * the same, and guessing gets no better, because `rate_limits.otp_verify` counts the tries of the number above the code.
     */
    private function keepOrStandIn(OtpHasher $hasher, Clock $clock, string $phoneHash, CodePurpose $stored, ?string $accountId, int $minutes, ?string $asksFor): void
    {
        $now = $clock->now();
        $kept = OtpCode::query()->where('phone_hash', Bytea::literal($phoneHash))->where('audience', $this->surface->audience())
            ->whereIn('purpose', $this->purpose->storedValues())->where('asked_by_user_id', $this->askedBy())->whereNull('consumed_at')->where('expires_at', '>', $now->format('Y-m-d H:i:s.uP'))
            ->where('created_at', '>=', $now->subMinutes(self::LIVES * $minutes - $minutes)->format('Y-m-d H:i:s.uP'))
            ->toBase()->update(['attempts' => 0, 'expires_at' => $now->addMinutes($minutes)->format('Y-m-d H:i:s.uP'), 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
        if ($kept === 0) {
            $this->replace($hasher, $clock, $phoneHash, $stored, $accountId, $minutes, bin2hex(random_bytes(32)), $asksFor);
        }
    }

    /** Ends the older live codes and writes this one. */
    private function replace(OtpHasher $hasher, Clock $clock, string $phoneHash, CodePurpose $stored, ?string $accountId, int $minutes, string $code, ?string $asksFor): void
    {
        DB::transaction(function () use ($hasher, $clock, $phoneHash, $stored, $accountId, $minutes, $code, $asksFor): void {
            $now = $clock->now();
            $at = $now->format('Y-m-d H:i:s.uP');
            $family = $this->purpose->storedValues();
            $marks = implode(', ', array_fill(0, count($family), '?'));

            $voided = DB::select("UPDATE otp_codes SET consumed_at = ?, updated_at = ?
                WHERE phone_hash = ? AND audience = ? AND purpose IN ({$marks}) AND consumed_at IS NULL AND expires_at > ?
                RETURNING id", [$at, $at, Bytea::literal($phoneHash), $this->surface->audience(), ...$family, $at]);
            foreach ($voided as $_) {
                AuthEvent::query()->create([
                    'user_id' => $accountId,
                    'phone_hash' => $phoneHash,
                    'event' => 'code_voided',
                    'factor' => 'code',
                    'occurred_at' => $now,
                    'created_at' => $now,
                ]);
            }

            $id = (string) Str::uuid7();
            OtpCode::query()->create([
                'id' => $id,
                'phone_hash' => $phoneHash,
                'purpose' => $stored->value,
                'audience' => $this->surface->audience(),
                'code_hash' => $hasher->hash($id, $code),
                'asked_by_user_id' => $this->askedBy(),
                // Written with the code, from the same look at the number as its text.
                'asks_for' => $asksFor,
                'attempts' => 0,
                'expires_at' => $now->addMinutes($minutes),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * @return array{0: ?CodePurpose, 1: ?string, 2: bool} the purpose to store (null = write nothing), the account it
     *                                                     names, and whether the row is a stand-in that is never sent
     */
    private function decide(string $phoneHash): array
    {
        $accounts = User::query()
            ->where('phone_hash', Bytea::literal($phoneHash))
            ->whereIn('account_kind', $this->surface->accountKinds())
            ->get(['id', 'status']);
        $active = $accounts->firstWhere('status', 'active');
        $resets = $accounts->first(fn (User $user): bool => in_array($user->status, ['active', 'closed'], true));

        return match ($this->purpose) {
            CodePurpose::SignIn => [$accounts->isEmpty() ? CodePurpose::SignUp : CodePurpose::SignIn, $accounts->first()?->id, false],
            CodePurpose::StaffSignIn, CodePurpose::NewDevice => [$active === null ? null : $this->purpose, $active?->id, false],
            // Patient side: a row for every number (B-N1); only a patient account that is active or switched off (plan-WP-08
            // decision 51: the way back needs the PIN) gets a code that works.
            CodePurpose::PinReset => [$this->surface->isPatientSide() ? CodePurpose::PinReset : null, $resets?->id, $resets === null],
            CodePurpose::PhoneChangeOld => [...$this->phoneMoveOld($phoneHash), false],
            CodePurpose::PhoneChangeNew => [$this->signedInActive() === null ? null : CodePurpose::PhoneChangeNew, $this->userId, false],
            // plan-WP-08 decision 37: the guest number move. Always written, for any number, naming no account, so the
            // answer and its timing never depend on the number.
            CodePurpose::PhoneMoveNew => [CodePurpose::PhoneMoveNew, null, false],
            // plan-WP-11 decision 5: a number that has a doctor account already, in any status, gets nothing; whoever asked
            // is told nothing, and the wrong-code answer of this surface names no tries left.
            CodePurpose::DoctorSignUp => [$accounts->isEmpty() ? CodePurpose::DoctorSignUp : null, null, false],
            // plan-WP-15 decision 34: a phone of our people, asked for by an admin with a fresh second step; it needs no account.
            CodePurpose::AlarmPhone => [CodePurpose::AlarmPhone, null, false],
            // plan-WP-24 decision 20: a health worker asks on the surface of our people for the number of a patient beside them. Whether
            // an account holds it and in what state, the next step does not tell.
            CodePurpose::AssistSession => [CodePurpose::AssistSession, null, ! $this->isOfActivePatient($phoneHash)],
            // plan-WP-24 decision 25: the yes to a consult, read out to the health worker who asked for it.
            CodePurpose::ConsentProof => [CodePurpose::ConsentProof, null, ! $this->isOfActivePatient($phoneHash)],
            // plan-WP-24 decision 27: the health worker registers somebody. Which of the two happens, and that neither can, only the holder of
            // the phone learns. A sign-up on one's own phone is asked for as a sign-in.
            CodePurpose::SignUp => $this->askedBy() === null ? [null, null, false]
                : [CodePurpose::SignUp, null, ! $this->isOfActivePatient($phoneHash) && ! Container::getInstance()->make(SignInGates::class)->mayRegister($phoneHash)],
            default => [null, null, false],
        };
    }

    /** @return array{0: ?CodePurpose, 1: ?string} */
    private function phoneMoveOld(string $phoneHash): array
    {
        $user = $this->signedInActive();
        $holds = $user !== null && is_string($user->phone_hash) && hash_equals($user->phone_hash, $phoneHash)
            && in_array($user->account_kind, $this->surface->accountKinds(), true);

        return [$holds ? CodePurpose::PhoneChangeOld : null, $user?->id];
    }

    private function signedInActive(): ?User
    {
        $user = $this->userId === null ? null : User::query()->find($this->userId);

        return $user instanceof User && $user->status === 'active' ? $user : null;
    }

    private function text(?string $asksFor, string $code, int $minutes): string
    {
        $brand = BrandTheme::for(Request::create('/'))->name($this->locale);
        $asker = in_array($this->purpose, [CodePurpose::AssistSession, CodePurpose::SignUp, CodePurpose::ConsentProof], true) ? User::query()->find($this->askedBy()) : null;
        $texts = match (true) {
            $asker === null => self::TEXT,
            $asksFor === 'family' => self::FAMILY_TEXT,
            $asksFor === 'register' => self::REGISTER_TEXT,
            $this->purpose === CodePurpose::ConsentProof => self::CONSENT_TEXT,
            default => self::ASSIST_TEXT,
        };

        return strtr($texts[$this->locale] ?? $texts['bn'], [
            '{brand}' => $brand, '{code}' => $code, '{m}' => (string) $minutes,
            '{name}' => $asker === null ? '' : Str::limit(Container::getInstance()->make(AccountDisplayName::class)->for($asker), self::LONGEST_NAME),
        ]);
    }
}
