<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

/** The public addresses of a doctor's photo (plan-WP-11 decision 18): paths of this server, or null without a photo. */
final class DoctorPhotoPath
{
    public static function of(?string $photoFileId): ?string
    {
        return $photoFileId === null ? null : route('doctors.photo', ['file' => $photoFileId], absolute: false);
    }

    /** Answers the photo itself when it has no small copy, so a list never asks for the copies. */
    public static function small(?string $photoFileId): ?string
    {
        return $photoFileId === null ? null : route('doctors.photo.small', ['file' => $photoFileId], absolute: false);
    }
}
