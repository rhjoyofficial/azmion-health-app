<?php

declare(strict_types=1);

use App\Modules\Payments\Http\Controllers\Bank\NoticeController;
use App\Modules\Payments\Http\Controllers\Bank\ReturnController;
use Illuminate\Support\Facades\Route;

// What the bank and a browser that comes from it call (plan-WP-13 decisions 10 and 11). No session, no form token, nobody is signed in:
// both stand on the public list of RouteCoverageTest. Nothing that is sent here is believed; it only makes us ask the bank.
Route::post('webhooks/sslcommerz/ipn', [NoticeController::class, 'store'])->middleware('throttle:webhooks')->name('webhooks.sslcommerz.ipn');
Route::match(['GET', 'POST'], 'payments/sslcommerz/return/{result}', [ReturnController::class, 'show'])
    ->whereIn('result', ['success', 'fail', 'cancel'])->middleware('throttle:public')->name('payments.sslcommerz.return');
