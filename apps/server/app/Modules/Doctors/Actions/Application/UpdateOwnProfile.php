<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Doctors\Support\OwnDoctor;
use Illuminate\Support\Facades\DB;

/**
 * What a doctor changes alone after the approval, live at once (plan-WP-11 decision 47): the languages and the number the
 * team calls. That number is never public.
 */
final class UpdateOwnProfile
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  list<string>  $languages */
    public function handle(User $user, array $languages, ?string $contactPhone): void
    {
        DB::transaction(function () use ($user, $languages, $contactPhone): void {
            $doctor = $this->own->lockPractising($user);
            $doctor->contact_phone = $contactPhone;
            if ($doctor->languages !== $languages) {
                // Set only when it differs: PostgreSQL writes an array its own way, so an equal list would look changed.
                $doctor->languages = $languages;
            }
            $changed = $doctor->getDirty();
            if ($changed === []) {
                return;
            }
            $before = array_intersect_key($doctor->getOriginal(), $changed);
            $doctor->save();
            $this->audit->audit('doctor.profile_updated', $doctor, $before, array_intersect_key($doctor->attributesToArray(), $changed));
        }, 3);
    }
}
