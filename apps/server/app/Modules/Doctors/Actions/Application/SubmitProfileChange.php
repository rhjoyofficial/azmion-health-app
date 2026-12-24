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
 * the old ones (plan-WP-11 decision 47). A new change takes the place of the one that waits, but what it does not name stays:
 * the photo that waits goes only when a new one comes or when the doctor takes it away (word of the lead, 23 Dec).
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
     * @param  array{bio_bn?: string|null, bio_en?: string|null}  $bios  a key that is not there keeps the text that waits, or that of now
     * @return bool false when nothing waits any more: the doctor took back what was waiting
     *
     * @throws DoctorProblem
     */
    public function handle(User $user, array $bios, ?string $photoBytes, bool $removesPhoto = false): bool
    {
        $photo = $photoBytes === null ? null : $this->photos->store($this->own->get($user)->id, $photoBytes, $user->id);
        $isSaved = false;
        try {
            return DB::transaction(function () use ($user, $bios, $photo, $removesPhoto, &$isSaved): bool {
                // A notice that fails after the commit must not take the files of a saved change.
                DB::afterCommit(function () use (&$isSaved): void {
                    $isSaved = true;
                });
                $doctor = $this->own->lockPractising($user);
                $live = ['pending_bio_bn' => $doctor->bio_bn, 'pending_bio_en' => $doctor->bio_en, 'pending_photo_file_id' => null];
                $before = $doctor->only(array_keys($live));
                $hadOne = $doctor->pending_submitted_at !== null;
                $base = $hadOne ? $before : $live;
                $wanted = [
                    'pending_bio_bn' => array_key_exists('bio_bn', $bios) ? $bios['bio_bn'] : $base['pending_bio_bn'],
                    'pending_bio_en' => array_key_exists('bio_en', $bios) ? $bios['bio_en'] : $base['pending_bio_en'],
                    'pending_photo_file_id' => $photo->id ?? ($removesPhoto ? null : $base['pending_photo_file_id']),
                ];
                if ($wanted === $base) {
                    throw new DoctorProblem('nothing_changed', 422, namespace: 'doctors');
                }

                $waits = $wanted !== $live;
                if (! $waits) {
                    $wanted = array_fill_keys(array_keys($wanted), null);
                }
                $doctor->fill([...$wanted, 'pending_submitted_at' => $waits ? $this->clock->now() : null])->save();
                $this->audit->audit('doctor.profile_updated', $doctor, $before, $wanted);
                if ($before['pending_photo_file_id'] !== $wanted['pending_photo_file_id']) {
                    $this->photos->removeAfterCommit($before['pending_photo_file_id']);
                }
                if ($waits) {
                    ReviewerNotices::application();
                }

                return $waits;
            }, 3);
        } catch (Throwable $e) {
            if ($photo !== null && ! $isSaved) {
                $this->photos->remove($photo, 'photo not kept');
            }

            throw $e;
        }
    }
}
