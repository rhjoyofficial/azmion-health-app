<?php

declare(strict_types=1);

// The public health videos (plan-WP-10 decision 24), in the group `site` (WebServiceProvider).

use App\Modules\Web\Http\Controllers\VideoController;
use App\Modules\Web\Http\Controllers\VideoListController;
use Illuminate\Support\Facades\Route;

Route::prefix('{locale}')->where(['locale' => 'bn|en'])->group(function (): void {
    Route::get('videos', VideoListController::class)->name('site.videos');
    Route::get('videos/{video}', VideoController::class)->whereUuid('video')->name('site.videos.show');
});
