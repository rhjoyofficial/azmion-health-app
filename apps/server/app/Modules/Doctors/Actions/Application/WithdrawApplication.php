<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\DataRights\ErasureRun;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Str;

/**
 * The person deletes the own application before it was ever sent (plan-WP-11 decisions 4 and 11): the PIN, then the erasure
 * of decision 58, asked again under its lock whether the application is still a draft. The caller signs the browser out.
 */
final class WithdrawApplication
{
    public const string RULE = 'doctors.application.withdrawn';

    public function __construct(
        private readonly OwnDoctor $own,
        private readonly VerifyPin $verifyPin,
        private readonly EraseDoctorApplication $erase,
    ) {}

    /** @throws AuthProblem|DoctorProblem application_closed (409), not_erased_yet (409) */
    public function handle(User $user, string $pin): void
    {
        $doctor = $this->own->get($user);
        $this->verifyPin->handle($user, $pin);

        $run = new ErasureRun('data_rights', self::RULE, 'own request', (string) Str::uuid7());
        $outcome = $this->erase->handle($doctor->id, fn (Doctor $now): ?ErasureRun => $now->status === DoctorStatus::Draft->value ? $run : null);

        match ($outcome) {
            ErasureOutcome::Erased => null,
            ErasureOutcome::NotDue => throw new DoctorProblem('application_closed', 409, namespace: 'doctors'),
            // Not why: a hold is never told to the person it is about.
            ErasureOutcome::Kept => throw new DoctorProblem('not_erased_yet', 409, namespace: 'doctors'),
        };
    }
}
