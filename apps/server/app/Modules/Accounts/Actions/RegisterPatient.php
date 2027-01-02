<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Auth\Contracts\InviteDoor;
use App\Modules\Accounts\Actions\Support\MakePatientLogin;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\SetPin;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInResult;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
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
        private readonly MakePatientLogin $make,
        private readonly SetPin $setPin,
        private readonly RecordConsentTicks $consent,
        private readonly SignInFlow $flow,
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

        try {
            return DB::transaction(function () use ($surface, $ticket, $details, $ticks, $versions, $shownLocale, $device, $inviteCode): SignInResult {
                $row = $this->tickets->consume($ticket, TicketKind::SignUp, $surface);
                $phoneHash = (string) $row->getAttribute('phone_hash');
                $state = $row->getAttribute('state_enc');
                $phone = is_array($state) && is_string($state['phone'] ?? null) ? $state['phone'] : throw CodeProblem::ticketInvalid();
                [$user, $person] = $this->make->handle($phone, $phoneHash, [
                    'display_name' => $details['name'],
                    'birth_date' => $details['birth_date'],
                    'sex' => $details['sex'],
                    'upazila_id' => $details['upazila_id'],
                    'preferred_language' => $details['language'],
                ], said: ['surface' => $surface->value]);
                $this->setPin->handle($user, $details['pin'], $details['pin_confirmation']);

                $result = $this->flow->establish($surface, $user, $device, true);
                $this->consent->handle($user, (string) $person->getKey(), $ticks, $versions, $shownLocale, 'signup', $result->deviceSessionId);
                $this->invites->take($user, $inviteCode, $device->fingerprintHash);

                return $result;
            });
        } catch (UniqueConstraintViolationException) {
            throw new AuthProblem('number_taken', 409);
        }
    }
}
