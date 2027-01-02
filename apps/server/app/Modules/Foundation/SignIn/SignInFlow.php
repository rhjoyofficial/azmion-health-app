<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SignInGates;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\People\Contracts\WayBack;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\ConfirmTotp;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\ResetPin;
use App\Modules\Foundation\Actions\SetPin;
use App\Modules\Foundation\Actions\StartDeviceSession;
use App\Modules\Foundation\Actions\StartTotpEnrolment;
use App\Modules\Foundation\Actions\TrustDevice;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\Actions\VerifySecondStep;
use App\Modules\Foundation\Models\AuthTicket;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\CodeRequested;
use App\Modules\Foundation\Support\IssuedTicket;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TicketKind;
use App\Modules\Foundation\Support\TwoStepRoles;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The ONE sign-in state machine for every surface (plan-WP-07 decision 26 with R4, R7, R10, R11, R14, R24, R25).
 * Web and API controllers both call it; it is, with StepUp and SignOut, the only class that calls Auth::login,
 * createToken or regenerates a session for a sign-in (the source-scan test of R10).
 *
 * The steps and their order live in SignInStep (explicit transition table). The rules decided here, each in ONE place:
 * - after the code (`openAccount`): the number of a closed staff, doctor or partner account answers `number_had_account`
 *   (R25); a switched-off patient (`closed`, CR-28) goes on exactly like an active one, up to the gate `switched_off`; the doctor app takes only DOC,
 *   DUT or SUP (403 `not_a_doctor_account`); a patient whose PIN must be reset goes to the reset (gate
 *   `pin_reset_required`); a staff or doctor account without a PIN goes on only inside its admin-opened window (R7),
 *   else 423 `ask_admin`; otherwise a `second_step` ticket is issued;
 * - skipping the second step (`maySkipSecondStep`): ONLY when two-step is off AND every current role is on the current
 *   list (R11) AND the account is active with no forced reset AND the surface accepts the kind AND the device is
 *   known by a trust token of THIS user on a live trusted row of the same app (decision 21: proven, never claimed);
 * - the gates of decision 23 (`nextGate`), in order, after the second step: the way back of a switched-off patient, only when
 *   the second step really passed (plan-WP-08 decision 51); account active, forced PIN reset, PIN for
 *   staff and doctors, two-step set up where a role needs it, current consent (patient side). A gate is answered only
 *   on a ticket whose second step passed (state `stage = gates`), and only the gate that is next;
 * - the finish (`establish`): the ticket is spent once, the device session is started or reused (R4) and trusted
 *   (token rotated), a web session is logged in with a regenerated id, an app gets ONE Sanctum token with its ability
 *   (`app:patient` / `app:doctor`) and `expires_at` from `sessions.mobile_max_days`, bound to the device session.
 * No session, no token and no trust change happen on any other path.
 */
final class SignInFlow
{
    /** Web session keys of a signed-in browser (EnsureDeviceSessionActive, IdleTimeout, EnsureSurface read them). */
    public const string SESSION_DEVICE = 'auth.device_session_id';

    public const string SESSION_SURFACE = 'auth.surface';

    public const string SESSION_LAST_ACTIVITY = 'auth.last_activity';

    public function __construct(
        private readonly RequestCode $requestCode,
        private readonly VerifyCode $verifyCode,
        private readonly IssueTicket $issue,
        private readonly ConsumeTicket $tickets,
        private readonly VerifySecondStep $secondStep,
        private readonly SetPin $setPin,
        private readonly ResetPin $resetPin,
        private readonly StartTotpEnrolment $startTotp,
        private readonly ConfirmTotp $confirmTotp,
        private readonly StartDeviceSession $devices,
        private readonly TrustDevice $trust,
        private readonly TwoStepRoles $roles,
        private readonly SignInGates $gates,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
        private readonly AuthFactory $auth,
        private readonly WayBack $wayBack,
    ) {}

    /** The purpose a sign-in code has on this surface (decision 6). */
    public static function signInPurpose(Surface $surface): string
    {
        return $surface->isPatientSide() ? CodePurpose::SignIn->value : CodePurpose::StaffSignIn->value;
    }

    /** Step 1: ask for a code; the same answer whatever the phone (RequestCode, decision 7). @throws CodeProblem */
    public function requestCode(Surface $surface, string $phone, string $locale, string $purpose = '', ?DeviceInfo $device = null): CodeRequested
    {
        return $this->requestCode->handle($phone, self::requestPurpose($surface, $purpose), $surface, $locale, device: $device);
    }

    /**
     * The purpose a guest's code request stands for (decision 6, RT-50). No purpose is a sign-in. A sign-in under any of
     * its names (`sign_in`, `sign_up`, `new_device`, and `staff_sign_in` where the surface takes it) is a sign-in code of
     * the surface; `pin_reset` only on the patient side (R1). Everything else is refused with 422 before anything is
     * written: the server-only purposes, an unknown word, and the phone move codes (asked only by the signed-in phone
     * move, which calls RequestCode with its user).
     *
     * @throws CodeProblem purpose_not_allowed
     */
    private static function requestPurpose(Surface $surface, string $purpose): string
    {
        if ($purpose === '') {
            return self::signInPurpose($surface);
        }

        return match (CodePurpose::forRequest($purpose, $surface)) {
            CodePurpose::SignIn, CodePurpose::StaffSignIn, CodePurpose::NewDevice => self::signInPurpose($surface),
            CodePurpose::PinReset => $surface->isPatientSide() ? CodePurpose::PinReset->value : throw CodeProblem::purposeNotAllowed(),
            default => throw CodeProblem::purposeNotAllowed(),
        };
    }

    /**
     * Step 2: the code. A wrong code was counted (committed) by VerifyCode and is thrown as its problem.
     *
     * @throws CodeProblem|AuthProblem
     */
    public function verifyCode(Surface $surface, string $phone, string $code, DeviceInfo $device): SignInResult
    {
        $opened = $this->underAccountLock($surface, $phone, fn (): SignInResult|IssuedTicket => $this->openByCode($surface, $phone, $code));

        return $opened instanceof SignInResult ? $opened : $this->afterTicket($surface, $opened, $device, SignInStep::Code);
    }

    /**
     * The code is spent and the ticket it wins is stored in ONE transaction, under the lock of the account that holds the
     * number (review RW8D2, L-4). "Sign out everywhere" and a staff lock hold the same lock while they spend codes and
     * tickets: whatever came before them they spend, whatever comes after them needs a new code. A refusal is thrown after
     * the commit, so a counted wrong try and a spent code stay (R5).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws CodeProblem|AuthProblem
     */
    private function underAccountLock(Surface $surface, string $phone, Closure $work): mixed
    {
        $e164 = BdPhone::tryParse($phone) ?? throw CodeProblem::phoneInvalid();
        $done = DB::transaction(function () use ($surface, $e164, $work): mixed {
            $this->lock->lockHolders(BlindIndex::of(BlindIndex::PHONE, $e164), $surface->accountKinds());
            try {
                return $work();
            } catch (CodeProblem|AuthProblem $refused) {
                return $refused;
            }
        }, 2);

        return $done instanceof CodeProblem || $done instanceof AuthProblem ? throw $done : $done;
    }

    /** @throws CodeProblem|AuthProblem */
    private function openByCode(Surface $surface, string $phone, string $code): SignInResult|IssuedTicket
    {
        $check = $this->verifyCode->handle($phone, self::signInPurpose($surface), $surface, $code);
        if (! $check->passed) {
            throw $check->problem();
        }

        $accounts = User::query()
            ->where('phone_hash', Bytea::literal($check->phoneHash))
            ->whereIn('account_kind', $surface->accountKinds())
            ->orderBy('account_kind')
            ->get();

        if ($accounts->isEmpty()) {
            // Patient side: no patient account holds the number, so this is a sign-up. A staff code exists only for
            // an account that existed when it was sent; gone since then, the code says nothing more.
            return $surface->isPatientSide() ? $this->startSignUp($surface, $check->phoneHash, $check->e164) : throw CodeProblem::codeInvalid(null);
        }
        if ($accounts->count() > 1) {
            // R24: one phone holds a staff AND a partner account; the person picks one (both proven by the same code).
            return new SignInResult(SignInStep::Code->to(SignInStep::ChooseAccount),
                accounts: array_values($accounts->pluck('account_kind')->map(fn (mixed $kind): string => (string) $kind)->all()));
        }

        return $this->openAccount($surface, $accounts->firstOrFail(), $check->phoneHash, SignInStep::Code);
    }

    /** R24: the account chosen after a code that matched two (admin surface). @throws CodeProblem|AuthProblem */
    public function chooseAccount(Surface $surface, string $phoneHash, string $kind, DeviceInfo $device): SignInResult
    {
        $user = $surface->accepts($kind) ? User::query()->where('phone_hash', Bytea::literal($phoneHash))
            ->where('account_kind', $kind)->first() : null;

        if (! $user instanceof User) {
            throw CodeProblem::ticketInvalid();
        }
        $opened = $this->openAccount($surface, $user, $phoneHash, SignInStep::ChooseAccount);

        return $opened instanceof SignInResult ? $opened : $this->afterTicket($surface, $opened, $device, SignInStep::ChooseAccount);
    }

    /** Step 3: the second step on its ticket. @throws CodeProblem|AuthProblem */
    public function secondStep(Surface $surface, string $ticket, ?string $pin, ?string $code, ?string $recoveryCode, DeviceInfo $device): SignInResult
    {
        $row = $this->tickets->find($ticket, TicketKind::SecondStep, $surface);
        if (self::stage($row) !== 'second_step') {
            throw CodeProblem::ticketInvalid();
        }
        $user = User::query()->findOrFail((string) $row->getAttribute('user_id'));
        if ($user->status !== 'active' && ! $this->isSwitchedOff($user)) {
            throw new AuthProblem('account_locked', 423);
        }
        // A sign-in begun with a code to a number the account no longer holds (a phone move finished since) acts on the
        // account no more, not even as a counted try (verifier round 5, R5-L2). A plain read: a move that commits after
        // it orders this step before the move, which leaves PINs and counts alone; the finish asks again under the lock.
        if (! $this->tickets->numberStillHeld($row, $user)) {
            throw CodeProblem::ticketInvalid();
        }

        $passed = $this->secondStep->handle($user, $pin, $code, $recoveryCode);
        $this->setStage($row, 'gates', true);

        return $this->nextOrDone($surface, $user, $ticket, $row, $device, SignInStep::SecondStep,
            $passed->usedRecoveryCode() ? $passed->recoveryCodesLeft : null);
    }

    /** The sign-in's current gate user: only on a ticket whose second step passed, and only the gate that is next. @throws CodeProblem|AuthProblem */
    public function atGate(Surface $surface, string $ticket, SignInStep $gate): User
    {
        $row = $this->tickets->find($ticket, TicketKind::SecondStep, $surface);
        $user = User::query()->find((string) $row->getAttribute('user_id'));
        if (self::stage($row) !== 'gates' || ! $user instanceof User) {
            throw CodeProblem::ticketInvalid();
        }
        // As at the PIN step (R5-L2): a gate writes to the account (a PIN, an authenticator, consent), so a sign-in begun
        // with a code to a number the account no longer holds answers no gate. The finish asks again under the lock.
        if (! $this->tickets->numberStillHeld($row, $user)) {
            throw CodeProblem::ticketInvalid();
        }
        // An authenticator enrolment started at the enrol gate creates the two-factor row, which closes the gate by the
        // rules of nextGate; it stays open for this ticket until the enrolment is confirmed or the PIN is chosen.
        $pendingHere = $gate === SignInStep::GateEnrol && self::enrolPending($row)
            && is_string(UserTwoFactor::query()->where('user_id', $user->id)->value('pending_secret_enc'));
        if (! $pendingHere && $this->nextGate($surface, $user, self::secondStepPassed($row)) !== $gate) {
            throw CodeProblem::ticketInvalid();
        }

        return $user;
    }

    /** Gate: a staff or doctor account sets its first PIN inside the admin-opened window (R7). @throws CodeProblem|AuthProblem */
    public function setPinGate(Surface $surface, string $ticket, string $pin, string $pinAgain, DeviceInfo $device): SignInResult
    {
        $user = $this->atGate($surface, $ticket, SignInStep::GateSetPin);
        $this->setPin->handle($user, $pin, $pinAgain);

        return $this->continueAfterGate($surface, $ticket, $device, SignInStep::GateSetPin);
    }

    /**
     * Gate: two-step set up where a role needs it (decision 23, PIN by default, decision 15). `pin` turns it on with the
     * PIN method; `totp` without a code starts an authenticator enrolment (staff and doctors), with a code confirms it.
     *
     * @throws CodeProblem|AuthProblem
     */
    public function enrolGate(Surface $surface, string $ticket, string $method, ?string $code, DeviceInfo $device): SignInResult
    {
        $user = $this->atGate($surface, $ticket, SignInStep::GateEnrol);
        if ($method === 'totp' && ($code === null || $code === '')) {
            if (! in_array($user->account_kind, ['staff', 'doctor'], true)) {
                throw CodeProblem::purposeNotAllowed();
            }

            $totp = $this->startTotp->handle($user);
            $row = $this->tickets->find($ticket, TicketKind::SecondStep, $surface);
            $state = $row->getAttribute('state_enc');
            $row->forceFill(['state_enc' => [...(is_array($state) ? $state : []), 'enrol_pending' => true]])->save();

            return new SignInResult(SignInStep::GateEnrol, $user, $ticket, totp: $totp);
        }

        $codes = $method === 'totp' ? $this->confirmTotp->handle($user, (string) $code) : null;
        $this->turnOnPinMethod($user);

        return $this->continueAfterGate($surface, $ticket, $device, SignInStep::GateEnrol, $codes);
    }

    /**
     * After a gate was answered (here or by another module through atGate, the consent gate of Accounts): the next gate,
     * or the finished sign-in.
     *
     * @param  list<string>|null  $recoveryCodes  to show once
     *
     * @throws CodeProblem|AuthProblem
     */
    public function continueAfterGate(Surface $surface, string $ticket, DeviceInfo $device, SignInStep $from, ?array $recoveryCodes = null): SignInResult
    {
        $row = $this->tickets->find($ticket, TicketKind::SecondStep, $surface);
        $user = User::query()->find((string) $row->getAttribute('user_id'));
        if (self::stage($row) !== 'gates' || ! $user instanceof User) {
            throw CodeProblem::ticketInvalid();
        }

        return $this->nextOrDone($surface, $user, $ticket, $row, $device, $from, null, $recoveryCodes);
    }

    /** Forgot PIN, after the code (FL-02, R1: patient side only): a `pin_reset` ticket. @throws CodeProblem */
    public function verifyPinResetCode(Surface $surface, string $phone, string $code): SignInResult
    {
        if (! $surface->isPatientSide()) {
            throw CodeProblem::purposeNotAllowed();
        }

        return $this->underAccountLock($surface, $phone, function () use ($surface, $phone, $code): SignInResult {
            $check = $this->verifyCode->handle($phone, CodePurpose::PinReset->value, $surface, $code);
            if (! $check->passed) {
                throw $check->problem();
            }
            $user = User::query()->where('phone_hash', Bytea::literal($check->phoneHash))->where('account_kind', 'patient')
                ->whereIn('status', ['active', 'closed'])->first();
            if (! $user instanceof User) {
                throw CodeProblem::codeInvalid(null);
            }
            $issued = $this->issue->handle(TicketKind::PinReset, $surface, $check->phoneHash, 'patient', $user->id);

            return new SignInResult(SignInStep::Code, $user, $issued->ticket);
        });
    }

    /**
     * Forgot PIN, the new PIN: the ticket is spent in the same transaction as the reset (ResetPin's refusals roll it back).
     * The account is locked first, then its ticket is spent (the order of every path that signs devices out). Under that
     * lock a ticket won with a code to a number the account no longer holds is refused before anything is written, so it
     * is not spent (verifier round 5, R5-L2: after a phone move the old number's ticket still reset the PIN).
     */
    public function resetPin(Surface $surface, string $ticket, string $pin, string $pinAgain): void
    {
        DB::transaction(function () use ($surface, $ticket, $pin, $pinAgain): void {
            $row = $this->tickets->find($ticket, TicketKind::PinReset, $surface);
            $userId = (string) $row->getAttribute('user_id');
            $this->lock->lockUser($userId);
            $user = User::query()->findOrFail($userId);
            // A lock spends the account's open tickets (LockAccount); one stored in the instant after a lock committed
            // is not spent by it, so the status is read here, under the lock, too (round 5 follow-up).
            // A switched-off patient may set a new PIN (plan-WP-08 decision 51): it signs nobody in, and the way back asks it.
            if ($user->status !== 'active' && ! $this->isSwitchedOff($user)) {
                throw new AuthProblem('account_locked', 423);
            }
            if (! $this->tickets->numberStillHeld($row, $user)) {
                throw CodeProblem::ticketInvalid();
            }
            $this->tickets->consume($ticket, TicketKind::PinReset, $surface, null, $userId);
            $this->resetPin->handle($user, $pin, $pinAgain);
        });
    }

    /**
     * The finish of every sign-in: device session started or reused and trusted, then a web login or an app token.
     * Runs in the caller's transaction when there is one (RegisterPatient's single transaction, decision 36); the web
     * login itself happens after that transaction commits, never for a write that rolls back.
     */
    public function establish(Surface $surface, User $user, DeviceInfo $device, bool $secondStepPassed): SignInResult
    {
        return DB::transaction(function () use ($surface, $user, $device, $secondStepPassed): SignInResult {
            [$deviceSession, $new] = $this->devices->handle($user, $device, $secondStepPassed);
            $deviceSessionId = (string) $deviceSession->getKey();
            $trustToken = $this->trust->handle($deviceSession);

            $apiToken = null;
            $expiresAt = null;
            if (! $surface->isWeb()) {
                $days = $this->settings->json('sessions.mobile_max_days')[$surface === Surface::DoctorApp ? 'doctor' : 'patient'] ?? 1;
                $expires = $this->clock->now()->addDays(is_int($days) ? max(1, $days) : 1);
                $token = $user->createToken($surface->app(), [(string) $surface->ability()], $expires);
                $token->accessToken->forceFill(['device_session_id' => $deviceSessionId])->save();
                $apiToken = $token->plainTextToken;
                $expiresAt = $expires->utc()->toIso8601ZuluString();
            }

            $now = $this->clock->now();
            DB::update('UPDATE users SET last_login_at = ?, updated_at = ? WHERE id = ?', [$this->lock->time($now), $this->lock->time($now), $user->id]);
            $this->audit->audit('auth.signed_in', $user, after: ['surface' => $surface->value, 'new_device' => $new, 'second_step' => $secondStepPassed]);

            return new SignInResult(SignInStep::SignedIn, $user, deviceSessionId: $deviceSessionId, trustToken: $trustToken,
                apiToken: $apiToken, apiTokenExpiresAt: $expiresAt, newDevice: $new);
        });
    }

    /**
     * Skip the second step? Decision 26 + R11, in ONE place: two-step off AND every CURRENT role on the CURRENT list AND
     * the account active without a forced reset AND the surface accepts the kind AND a known device of this user.
     */
    public function maySkipSecondStep(Surface $surface, User $user, DeviceInfo $device): bool
    {
        $enabled = UserTwoFactor::query()->where('user_id', $user->id)->value('enabled');

        return $enabled === false
            && $this->roles->mayDisable($this->roles->activeCodes($user->id))
            && $user->status === 'active'
            && ! $user->pin_reset_required
            && $surface->accepts($user->account_kind)
            && $this->devices->knownRow($user, $device) !== null;
    }

    /**
     * The next gate of decision 23 for this user, or null when none is open. A switched-off patient stands at the way back
     * before every other gate, and only a sign-in whose second step passed: one that skipped it (a known device, while the
     * deletion was accepted in its middle) starts again.
     *
     * @throws AuthProblem account_locked, ask_admin
     * @throws CodeProblem ticket_invalid
     */
    public function nextGate(Surface $surface, User $user, bool $secondStepPassed): ?SignInStep
    {
        $user = $user->refresh();
        if ($this->isSwitchedOff($user)) {
            return $secondStepPassed && $surface->isPatientSide() ? SignInStep::GateSwitchedOff : throw CodeProblem::ticketInvalid();
        }
        if ($user->status !== 'active') {
            throw new AuthProblem('account_locked', 423);
        }
        $patient = $user->account_kind === 'patient';
        if ($user->pin_reset_required) {
            return $patient ? SignInStep::GatePinReset : throw AuthProblem::askAdmin();
        }
        if (! $patient && $user->pin_hash === null) {
            return $this->enrolWindowOpen($user) ? SignInStep::GateSetPin : throw AuthProblem::askAdmin();
        }
        $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->first();
        // No row reads as two-step on with the PIN (VerifySecondStep's default); staff choose their method once on the
        // admin surface (decision 15). A row that is off while a role needs it always reopens the gate (R11).
        if (($twoFactor === null && $surface === Surface::Admin) || ($twoFactor !== null && ! $twoFactor->enabled && $this->roles->required($user->id))) {
            return SignInStep::GateEnrol;
        }
        if ($surface->isPatientSide() && ! $this->gates->consentIsCurrent($user)) {
            return SignInStep::GateConsent;
        }

        return null;
    }

    /**
     * The account is known: where the sign-in stops at once, or the ticket it goes on with.
     *
     * @throws CodeProblem|AuthProblem
     */
    private function openAccount(Surface $surface, User $user, string $phoneHash, SignInStep $from): SignInResult|IssuedTicket
    {
        $off = $this->isSwitchedOff($user);
        if (($user->status === 'closed' && ! $off) || $user->status === 'erased') {
            throw new AuthProblem('number_had_account', 409);
        }
        if ($surface === Surface::DoctorApp && array_intersect($this->roles->activeCodes($user->id), Surface::DOCTOR_APP_ROLES) === []) {
            throw new AuthProblem('not_a_doctor_account', 403);
        }
        $patient = $user->account_kind === 'patient';
        if (($user->status === 'active' || $off) && $user->pin_reset_required) {
            return $patient ? new SignInResult($from->to(SignInStep::GatePinReset), $user) : throw AuthProblem::askAdmin();
        }

        if (! $patient && $user->pin_hash === null && $user->status === 'active') {
            // R7: no PIN yet; the code alone opens the set-PIN gate, only inside the admin-opened window.
            if (! $this->enrolWindowOpen($user)) {
                throw AuthProblem::askAdmin();
            }

            return $this->issue->handle(TicketKind::SecondStep, $surface, $phoneHash, $user->account_kind, $user->id, state: ['stage' => 'gates', 'second_step' => false]);
        }

        return $this->issue->handle(TicketKind::SecondStep, $surface, $phoneHash, $user->account_kind, $user->id, state: ['stage' => 'second_step']);
    }

    /**
     * The ticket of openAccount is stored: on to the next gate, the finish or the second step. Each asks again under the
     * account's lock whether the ticket is still good, so one that was spent meanwhile ends here.
     *
     * @throws CodeProblem|AuthProblem
     */
    private function afterTicket(Surface $surface, IssuedTicket $issued, DeviceInfo $device, SignInStep $from): SignInResult
    {
        $user = User::query()->findOrFail((string) $issued->model->getAttribute('user_id'));
        if (self::stage($issued->model) === 'gates') {
            return $this->nextOrDone($surface, $user, $issued->ticket, $issued->model, $device, $from);
        }
        if ($this->maySkipSecondStep($surface, $user, $device)) {
            // Skipped only because this device is known: the finish asks again under the account's lock (nextOrDone).
            $issued->model->forceFill(['state_enc' => ['stage' => 'gates', 'second_step' => false, 'known_device' => true]])->save();

            return $this->nextOrDone($surface, $user, $issued->ticket, $issued->model, $device, $from);
        }

        return new SignInResult($from->to(SignInStep::SecondStep), $user, $issued->ticket);
    }

    /** @throws CodeProblem|AuthProblem */
    private function startSignUp(Surface $surface, string $phoneHash, string $e164): SignInResult
    {
        if (! $this->gates->mayRegister($phoneHash)) {
            throw new AuthProblem('number_reuse_blocked', 409);
        }
        // The number the code proved rides in the encrypted ticket state: RegisterPatient writes it, never a typed one.
        $issued = $this->issue->handle(TicketKind::SignUp, $surface, $phoneHash, 'patient', null, state: ['phone' => $e164]);

        return new SignInResult(SignInStep::Code->to(SignInStep::SignUpConsent), ticket: $issued->ticket);
    }

    /**
     * @param  list<string>|null  $recoveryCodes
     *
     * @throws CodeProblem|AuthProblem
     */
    private function nextOrDone(Surface $surface, User $user, string $ticket, AuthTicket $row, DeviceInfo $device, SignInStep $from,
        ?int $recoveryCodesLeft = null, ?array $recoveryCodes = null): SignInResult
    {
        $secondStepPassed = self::secondStepPassed($row);
        $gate = $this->nextGate($surface, $user, $secondStepPassed);
        if ($gate !== null) {
            if ($gate !== $from) {
                $this->issue->renew($row);
            }

            return new SignInResult($from === $gate ? $gate : $from->to($gate), $user, $ticket,
                recoveryCodesLeft: $recoveryCodesLeft, recoveryCodes: $recoveryCodes);
        }

        $from->to(SignInStep::SignedIn);
        $state = $row->getAttribute('state_enc');
        $viaKnownDevice = is_array($state) && ($state['known_device'] ?? false) === true;

        // The finish takes the user row FIRST, then its ticket and its device row: the order of every path that signs
        // devices out (the phone move, the PIN reset, the staff lock, the freeze link). Before round 4 it took the
        // device row first and the user row last, and closed a deadlock with them (verifier round 4, R4-L5).
        // Under that lock the account is read again, because one of those paths may have finished while this sign-in
        // waited: a locked account is refused; so is a sign-in that began with a number the account no longer holds
        // (a phone move signs every other device out, and this one must not come in behind it), and one that skipped
        // the second step for a device that is no longer known. Each is refused before anything is written, so the
        // ticket is not spent. Run again once when PostgreSQL ends it at REPEATABLE READ (everything is read inside).
        $result = DB::transaction(function () use ($surface, $user, $ticket, $row, $device, $secondStepPassed, $viaKnownDevice): SignInResult {
            $this->lock->lockUser($user->id);
            $now = User::query()->findOrFail($user->id);
            if ($this->isSwitchedOff($now)) {
                // Switched off while this sign-in waited: it starts again and meets the way back.
                throw CodeProblem::ticketInvalid();
            }
            if ($now->status !== 'active') {
                throw new AuthProblem('account_locked', 423);
            }
            if (! $this->tickets->numberStillHeld($row, $now) || ($viaKnownDevice && $this->devices->knownRow($now, $device) === null)) {
                throw CodeProblem::ticketInvalid();
            }
            $this->tickets->consume($ticket, TicketKind::SecondStep, $surface, null, $user->id);

            return $this->establish($surface, $user, $device, $secondStepPassed);
        }, 2);

        return new SignInResult(SignInStep::SignedIn, $user, deviceSessionId: $result->deviceSessionId, trustToken: $result->trustToken,
            apiToken: $result->apiToken, apiTokenExpiresAt: $result->apiTokenExpiresAt, newDevice: $result->newDevice,
            recoveryCodesLeft: $recoveryCodesLeft, recoveryCodes: $recoveryCodes);
    }

    /** Web: log the account in on a regenerated session id (session fixation, decision 27) and bind the device session. */
    public function logIn(User $user, string $deviceSessionId, Surface $surface, Session $session): void
    {
        $this->auth->guard('web')->login($user);
        $session->regenerate();
        foreach (WebSignIn::PROGRESS_KEYS as $key) {
            $session->forget($key);
        }
        $session->put(self::SESSION_DEVICE, $deviceSessionId);
        $session->put(self::SESSION_SURFACE, $surface->value);
        $session->put(self::SESSION_LAST_ACTIVITY, $this->clock->now()->getTimestamp());
    }

    private function turnOnPinMethod(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->lock->lockUser($user->id);
            $twoFactor = UserTwoFactor::query()->firstOrNew(['user_id' => $user->id], ['method' => 'pin']);
            if ($twoFactor->exists && $twoFactor->enabled) {
                return;
            }
            $twoFactor->forceFill(['enabled' => true, 'disabled_at' => null, 'disabled_reason' => null])->save();
            $this->lock->event($user->id, 'two_step_on', null);
            $this->audit->audit('two_factor.enrolled', $twoFactor, after: ['method' => $twoFactor->method, 'enabled' => true]);
        }, 2);
    }

    private function enrolWindowOpen(User $user): bool
    {
        $until = UserTwoFactor::query()->where('user_id', $user->id)->value('enrol_until');

        return $until instanceof CarbonInterface && $this->clock->now()->lessThan($until);
    }

    /** An authenticator enrolment was started at the enrol gate of this ticket. */
    private static function enrolPending(AuthTicket $row): bool
    {
        $state = $row->getAttribute('state_enc');

        return is_array($state) && ($state['enrol_pending'] ?? false) === true;
    }

    /**
     * A patient whose deletion was accepted and waits for its date (CR-28): `closed`, while the number and the PIN still work. Without a way back it is
     * somebody who was erased already and is here from a copy again: they are told what everybody hears whose account is gone.
     */
    private function isSwitchedOff(User $user): bool
    {
        return $user->status === 'closed' && $user->account_kind === 'patient' && $this->wayBack->of($user->id) !== null;
    }

    /** The PIN (or authenticator) was really given in this sign-in, not skipped for a known device. */
    private static function secondStepPassed(AuthTicket $row): bool
    {
        $state = $row->getAttribute('state_enc');

        return is_array($state) && ($state['second_step'] ?? false) === true;
    }

    private static function stage(AuthTicket $row): ?string
    {
        $state = $row->getAttribute('state_enc');

        return is_array($state) && is_string($state['stage'] ?? null) ? $state['stage'] : null;
    }

    private function setStage(AuthTicket $row, string $stage, bool $secondStepPassed): void
    {
        $row->forceFill(['state_enc' => ['stage' => $stage, 'second_step' => $secondStepPassed]])->save();
    }
}
