<?php

declare(strict_types=1);

// The doctor pages of the website (plan-WP-10 decisions 10 and 28), in the group `site` (WebServiceProvider).

use App\Modules\Web\Http\Controllers\DoctorDirectoryController;
use App\Modules\Web\Http\Controllers\DoctorProfileController;
use Illuminate\Support\Facades\Route;

Route::prefix('{locale}')->where(['locale' => 'bn|en'])->group(function (): void {
    // The second limiter counts only a request with search text, on top of `site`; it stays last on this route.
    Route::get('doctors', DoctorDirectoryController::class)->middleware('throttle:site_search')->name('site.doctors');

    // An id (UUID) or, later, a slug: both fit the slug pattern, up to 80 characters.
    Route::get('doctors/{doctor}', DoctorProfileController::class)
        ->where('doctor', '(?=.{1,80}$)[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*')
        ->name('site.doctors.show');
});
