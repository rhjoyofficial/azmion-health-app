<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorPhotoFiles;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\ReviewerNotices;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A new bio or photo of a doctor: public text and a public picture, so it waits for a reviewer and the public page keeps
 * the old ones (plan-WP-11 decision 47). A new change takes the place of the one that waits, and its photo goes.
 *
 * What waits is the whole wanted text of both bios, also of the one that stays as it is: an empty one means "no text", never
 * "not changed". Only a photo that is not there means "keep the photo".
 */
final class SubmitProfileChange
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly DoctorPhotoFiles $photos,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array{bio_bn?: string|null, bio_en?: string|null}  $bios  a key that is not there keeps the text of now
     *
     * @throws DoctorProblem
     */
    public function handle(User $user, array $bios, ?string $photoBytes): void
    {
        $photo = $photoBytes === null ? null : $this->photos->store($this->own->get($user)->id, $photoBytes, $user->id);
        $isSaved = false;
        try {
            DB::transaction(function () use ($user, $bios, $photo, &$isSaved): void {
                // A notice that fails after the commit must not take the files of a saved change.
                DB::afterCommit(function () use (&$isSaved): void {
                    $isSaved = true;
                });
                $doctor = $this->own->lockPractising($user);
                $wanted = [
                    'pending_bio_bn' => array_key_exists('bio_bn', $bios) ? $bios['bio_bn'] : $doctor->bio_bn,
                    'pending_bio_en' => array_key_exists('bio_en', $bios) ? $bios['bio_en'] : $doctor->bio_en,
                    'pending_photo_file_id' => $photo?->id,
                ];
                if ($photo === null && $wanted['pending_bio_bn'] === $doctor->bio_bn && $wanted['pending_bio_en'] === $doctor->bio_en) {
                    throw new DoctorProblem('nothing_changed', 422, namespace: 'doctors');
                }

                $before = $doctor->only(array_keys($wanted));
                $doctor->fill([...$wanted, 'pending_submitted_at' => $this->clock->now()])->save();
                $this->audit->audit('doctor.profile_updated', $doctor, $before, $wanted);
                $this->photos->removeAfterCommit($before['pending_photo_file_id']);
                ReviewerNotices::application();
            }, 3);
        } catch (Throwable $e) {
            if ($photo !== null && ! $isSaved) {
                $this->photos->remove($photo, 'photo not kept');
            }

            throw $e;
        }
    }
}
