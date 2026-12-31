<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\InviteDoor;
use App\Core\Auth\Contracts\SignInGates;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\SetPin;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInResult;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Patient sign-up (FR-ACC-01, FL-01, plan-WP-07 decision 36, R25) in ONE transaction: the sign-up ticket is spent,
 * then `users` (kind patient, the phone the code proved, two-step on), the PIN (SetPin: method `pin`, enabled), the PAT
 * role, the own `persons` row with `completeness_pct` from `accounts.profile_required_fields`, the trusted device
 * session and the app token or web login (SignInFlow::establish), the consent rows pinned to the documents shown, audit
 * rows. Anything refused rolls everything back, the ticket included. A second submit of the same ticket gets 409
 * `ticket_used`; the same phone registered twice at once gets 409 `number_taken` (the unique index decides).
 */
final class RegisterPatient
{
    public function __construct(
        private readonly ConsumeTicket $tickets,
        private readonly SetPin $setPin,
        private readonly GrantRole $grantRole,
        private readonly RecordConsentTicks $consent,
        private readonly SignInFlow $flow,
        private readonly SignInGates $gates,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly InviteDoor $invites,
    ) {}

    /**
     * @param  array{name: string, birth_date: string, sex: string, upazila_id: string|null, language: string, pin: string, pin_confirmation: string}  $details
     *                                                                                                                                                           birth_date is Y-m-d
     * @param  array<string, mixed>  $ticks
     * @param  array<string, mixed>  $versions
     * @param  string  $shownLocale  the language of the texts shown, which is not the language chosen in the form
     * @param  string|null  $inviteCode  who invited them; an unknown code changes nothing
     *
     * @throws CodeProblem|AuthProblem|ValidationException
     */
    public function handle(Surface $surface, string $ticket, array $details, array $ticks, array $versions, string $shownLocale, DeviceInfo $device, ?string $inviteCode = null): SignInResult
    {
        if (! $surface->isPatientSide()) {
            throw CodeProblem::purposeNotAllowed();
        }
        SetPin::assertAcceptable($details['pin'], $details['pin_confirmation']);
        $birth = CarbonImmutable::createFromFormat('!Y-m-d', $details['birth_date']) ?: throw ValidationException::withMessages(['birth_date' => __('validation.date')]);
        $years = $this->settings->int('accounts.own_account_age');
        if ($birth->greaterThan($this->clock->now()->subYears($years)->startOfDay())) {
            throw ValidationException::withMessages(['birth_date' => Words::get('auth_errors.too_young', ['years' => $years])]);
        }

        try {
            return DB::transaction(function () use ($surface, $ticket, $details, $ticks, $versions, $shownLocale, $device, $birth, $inviteCode): SignInResult {
                $row = $this->tickets->consume($ticket, TicketKind::SignUp, $surface);
                $phoneHash = (string) $row->getAttribute('phone_hash');
                $state = $row->getAttribute('state_enc');
                $phone = is_array($state) && is_string($state['phone'] ?? null) ? $state['phone'] : throw CodeProblem::ticketInvalid();
                if (! $this->gates->mayRegister($phoneHash)) {
                    throw new AuthProblem('number_taken', 409);
                }

                $user = new User;
                $user->forceFill([
                    'id' => $user->newUniqueId(),
                    'account_kind' => 'patient',
                    'phone_enc' => $phone,
                    'phone_hash' => $phoneHash,
                    'locale' => $details['language'],
                    'two_factor_required' => false,
                    'status' => 'active',
                    'consent_check_due' => false,
                ])->save();
                $this->audit->audit('account.registered', $user, after: ['account_kind' => 'patient', 'surface' => $surface->value]);

                $this->setPin->handle($user, $details['pin'], $details['pin_confirmation']);
                $this->grantRole->handle($user, 'PAT');

                $person = new Person;
                $person->forceFill([
                    'user_id' => $user->id,
                    'display_name' => $details['name'],
                    'birth_date' => $birth,
                    'sex' => $details['sex'],
                    'upazila_id' => $details['upazila_id'],
                    'preferred_language' => $details['language'],
                    'completeness_pct' => $this->completeness($details),
                    'created_by' => $user->id,
                ])->save();
                $this->audit->audit('person.created', $person, after: ['own_profile' => true]);

                $result = $this->flow->establish($surface, $user, $device, true);
                $this->consent->handle($user, (string) $person->getKey(), $ticks, $versions, $shownLocale, 'signup', $result->deviceSessionId);
                $this->invites->take($user, $inviteCode, $device->fingerprintHash);

                return $result;
            });
        } catch (UniqueConstraintViolationException) {
            throw new AuthProblem('number_taken', 409);
        }
    }

    /** @param array<string, mixed> $details */
    private function completeness(array $details): int
    {
        $fields = $this->settings->list('accounts.profile_required_fields');
        if ($fields === []) {
            return 100;
        }
        $filled = array_filter($fields, fn (mixed $field): bool => match ($field) {
            'name' => ($details['name'] ?? '') !== '',
            'birth_date' => ($details['birth_date'] ?? '') !== '',
            'sex' => in_array($details['sex'] ?? null, ['female', 'male', 'other'], true),
            'area' => is_string($details['upazila_id'] ?? null),
            default => false,
        });

        return intdiv(100 * count($filled), count($fields));
    }
}
