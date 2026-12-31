<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Controllers\Partner\LabReportController;
use Illuminate\Support\Facades\Route;

// WP-22a: a lab adds the report of its order (AD-64). The right says that a role may do this at all; PartnerOrderRight says for which order.
Route::prefix('admin/partner/orders/{order}/report')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:services.lab_reports.upload'])
    ->name('admin.partner.reports.')->whereUuid(['order', 'upload', 'item'])->group(function (): void {
        Route::get('/', [LabReportController::class, 'create'])->middleware('throttle:api')->name('create');
        Route::post('/', [LabReportController::class, 'store'])->middleware('throttle:partner_actions')->name('store');
        Route::post('uploads', [LabReportController::class, 'open'])->middleware('throttle:upload')->name('uploads.store');
        Route::post('uploads/{upload}/pages', [LabReportController::class, 'page'])->middleware('throttle:upload_pages')->name('uploads.pages.store');
        Route::delete('uploads/{upload}', [LabReportController::class, 'giveUp'])->middleware('throttle:partner_actions')->name('uploads.destroy');
        Route::post('{item}/withdraw', [LabReportController::class, 'withdraw'])->middleware('throttle:partner_actions')->name('withdraw');
    });
