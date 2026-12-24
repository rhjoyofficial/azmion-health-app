<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorPhotoFiles;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The photo of an application (plan-WP-11 decision 18): drawn again by the server, stored with its small copy, and the
 * old one goes with its copy. After the approval a new photo waits for a reviewer (SubmitProfileChange).
 */
final class SetDoctorPhoto
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly DoctorPhotoFiles $photos,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem */
    public function handle(User $user, string $bytes): void
    {
        // The files are written before the transaction and taken away again when it fails (decision 59).
        $photo = $this->photos->store($this->own->get($user)->id, $bytes, $user->id);
        $isSaved = false;
        try {
            DB::transaction(function () use ($user, $photo, &$isSaved): void {
                // A notice that fails after the commit must not take the files of a saved change.
                DB::afterCommit(function () use (&$isSaved): void {
                    $isSaved = true;
                });
                $doctor = $this->own->lockApplication($user);
                $old = $doctor->photo_file_id;
                $doctor->fill(['photo_file_id' => $photo->id])->save();
                ETag::touch('doctors', $doctor->id);
                $this->audit->audit('doctor.profile_updated', $doctor, ['photo_file_id' => $old], ['photo_file_id' => $photo->id]);
                $this->photos->removeAfterCommit($old);
            }, 3);
        } catch (Throwable $e) {
            if (! $isSaved) {
                $this->photos->remove($photo, 'photo not kept');
            }

            throw $e;
        }
    }
}
