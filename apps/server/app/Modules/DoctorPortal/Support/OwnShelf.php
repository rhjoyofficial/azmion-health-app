<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Models\User;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Whose templates and favourites (plan-WP-19 decision 10): only the own ones. Every other id is the 404 of one that does not exist. */
final class OwnShelf
{
    /** Technical ends, no business values: a list that is read whole stays a list one can read. */
    public const int TEMPLATES = 200;

    public const int FAVOURITES = 300;

    public static function doctor(User $user): string
    {
        Gate::forUser($user)->authorize(WorkPermissions::TEMPLATES);

        return ApprovedDoctor::idOf($user) ?? throw new NotFoundHttpException;
    }

    /** One write after another for this doctor, so that two windows never pass the end together. Inside a transaction. */
    public static function lock(string $doctorId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["doctor_shelf:{$doctorId}"]);
    }
}
