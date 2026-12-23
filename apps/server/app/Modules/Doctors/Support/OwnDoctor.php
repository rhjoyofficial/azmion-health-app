<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The doctor row of a login, for the pages and Actions about oneself (plan-WP-11 group A). No page and no form carries a
 * doctor id: the row is always found from who is signed in. An erased application is not found.
 */
final class OwnDoctor
{
    public function __construct(private readonly ApplicationWindow $window) {}

    public function of(User $user): ?Doctor
    {
        return Doctor::query()->where('user_id', $user->id)->whereNull('erased_at')->first();
    }

    /** @throws ModelNotFoundException 404 */
    public function get(User $user): Doctor
    {
        return $this->of($user) ?? throw (new ModelNotFoundException)->setModel(Doctor::class);
    }

    /**
     * Inside a transaction: takes the row with a real write that changes nothing (decision 31), then reads it, so what the
     * Action decides on is what earlier writers committed.
     *
     * @throws ModelNotFoundException 404
     */
    public function lock(User $user): Doctor
    {
        DB::update('UPDATE doctors SET updated_at = updated_at WHERE user_id = ?::uuid AND erased_at IS NULL', [$user->id]);

        return $this->get($user);
    }

    /**
     * lock(), for a change of the application.
     *
     * @throws DoctorProblem 409 `application_closed`: it was sent meanwhile, or decided
     */
    public function lockApplication(User $user): Doctor
    {
        $doctor = $this->lock($user);
        if (! $this->window->isEditable($doctor)) {
            throw new DoctorProblem('application_closed', 409, namespace: 'doctors');
        }

        return $doctor;
    }

    /**
     * lock(), for what a doctor does after the approval.
     *
     * @throws ModelNotFoundException 404
     */
    public function lockPractising(User $user): Doctor
    {
        $doctor = $this->lock($user);

        return self::isPractising($doctor) ? $doctor : throw (new ModelNotFoundException)->setModel(Doctor::class);
    }

    /** Approved once and not gone: also while suspended, so that papers can be put right. */
    public static function isPractising(Doctor $doctor): bool
    {
        return in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true);
    }
}
