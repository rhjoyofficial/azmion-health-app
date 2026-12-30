<?php

declare(strict_types=1);

// The page that checks a paper (plan-WP-17 decisions 32 to 35): open to everybody. Not in the group `site`: it needs no menu and no script,
// and it answers under every address that was ever printed, in both languages, whatever language the website speaks by then.

use App\Modules\Prescriptions\Http\Middleware\CheckPageAnswer;
use App\Modules\Prescriptions\Http\Site\CheckPrescriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware([CheckPageAnswer::class, 'throttle:qr_verify'])
    ->where(['locale' => 'bn|en', 'code' => '[0-9A-Za-z]{26}', 'version' => '[1-9][0-9]{0,3}'])
    ->group(function (): void {
        Route::get('{locale}/rx/{code}/{version}', [CheckPrescriptionController::class, 'show'])->name('rx.check');
        Route::post('{locale}/rx/{code}/{version}', [CheckPrescriptionController::class, 'compare'])->name('rx.check.number');
    });
