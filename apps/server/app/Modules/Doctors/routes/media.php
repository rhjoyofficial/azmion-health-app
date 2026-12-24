<?php

declare(strict_types=1);

// Group C, the photo of a listed doctor (decision 18): GET /doctor-media/{file} and /doctor-media/{file}/small, with
// `throttle:media` and SiteRobotsHeader. Loaded OUTSIDE the web group: no session, no cookie.

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Modules\Doctors\Http\Controllers\DoctorPhotoController;
use Illuminate\Support\Facades\Route;

Route::middleware([SiteRobotsHeader::class, 'throttle:media'])->whereUuid('file')->group(function (): void {
    Route::get('doctor-media/{file}', [DoctorPhotoController::class, 'show'])->name('doctors.photo');
    Route::get('doctor-media/{file}/small', [DoctorPhotoController::class, 'small'])->name('doctors.photo.small');
});
