<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleModeRefusal;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\BmdcNumber;
use App\Modules\Doctors\Support\DoctorProblem;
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

/**
 * A new applicant (plan-WP-11 decision 6), in ONE transaction: the ticket is spent, then the login (kind doctor, the number
 * the code proved, two-step on), the PIN, the application as a draft and the device session. Anything refused undoes all of
 * it, the ticket too. The same ticket sent twice gets 409 `ticket_used`; two tickets of one number get 409 `number_taken`
 * (the unique index decides). No role is granted: that is the approval's work (decision 4).
 */
final class RegisterDoctorApplicant
{
    public function __construct(
        private readonly ConsumeTicket $tickets,
        private readonly SetPin $setPin,
        private readonly SignInFlow $flow,
        private readonly SampleMode $sample,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{full_name: string, sex: string, languages: list<string>, bmdc_number: string, pin: string, pin_confirmation: string}  $values  the BMDC number as typed
     *
     * @throws CodeProblem|AuthProblem|DoctorProblem
     */
    public function handle(string $ticket, array $values, DeviceInfo $device, string $locale = 'bn'): SignInResult
    {
        $number = BmdcNumber::tryFrom($values['bmdc_number']) ?? throw new DoctorProblem('bmdc_not_valid', 422, 'bmdc_number', 'doctors');
        SetPin::assertAcceptable($values['pin'], $values['pin_confirmation']);

        try {
            return DB::transaction(function () use ($ticket, $values, $device, $locale, $number): SignInResult {
                $row = $this->tickets->consume($ticket, TicketKind::SignUp, Surface::Console);
                $state = $row->getAttribute('state_enc');
                $phone = is_array($state) ? ($state[StartDoctorSignUp::PHONE] ?? null) : null;
                if (! is_string($phone)) {
                    throw CodeProblem::ticketInvalid();
                }
                try {
                    $this->sample->assertBmdcAllowed($number->value, false);
                } catch (SampleModeRefusal) {
                    throw new DoctorProblem('bmdc_sample_only', 422, 'bmdc_number', 'doctors');
                }

                $user = new User;
                $user->forceFill([
                    'id' => $user->newUniqueId(),
                    'account_kind' => 'doctor',
                    'phone_enc' => $phone,
                    'phone_hash' => (string) $row->getAttribute('phone_hash'),
                    'locale' => $locale,
                    'two_factor_required' => true,
                    'status' => 'active',
                ])->save();
                $doctor = new Doctor;
                $doctor->forceFill([
                    'user_id' => $user->id,
                    'full_name' => $values['full_name'],
                    'sex' => $values['sex'],
                    'languages' => $values['languages'],
                    'bmdc_number' => $number->value,
                    'status' => DoctorStatus::Draft->value,
                    'is_bookable' => false,
                    'is_sample' => false,
                ])->save();
                $this->audit->audit('doctor.registered', $doctor, after: ['user_id' => $user->id, 'status' => DoctorStatus::Draft->value]);
                $this->setPin->handle($user, $values['pin'], $values['pin_confirmation']);

                return $this->flow->establish(Surface::Console, $user, $device, true);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new AuthProblem('number_taken', 409);
        }
    }
}
