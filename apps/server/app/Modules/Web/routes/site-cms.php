<?php

declare(strict_types=1);

// The pages of the website that come from the CMS, and its two fallback routes (plan-WP-10 decisions 15 and 17), in the
// group `site` (WebServiceProvider).

use App\Modules\Web\Http\Controllers\BlogController;
use App\Modules\Web\Http\Controllers\CmsPageController;
use App\Modules\Web\Http\Controllers\FaqController;
use App\Modules\Web\Http\Controllers\HomeController;
use App\Modules\Web\Http\Controllers\LegalController;
use App\Modules\Web\Http\Controllers\ServicesController;
use App\Modules\Web\Http\Controllers\SiteNotFoundController;
use Illuminate\Support\Facades\Route;

Route::prefix('{locale}')->where(['locale' => 'bn|en', 'slug' => '(?=.{1,80}$)[a-z0-9]+(?:-[a-z0-9]+)*'])->group(function (): void {
    Route::get('/', HomeController::class)->name('site.home');
    Route::get('services', ServicesController::class)->name('site.services');
    Route::get('faq', FaqController::class)->name('site.faq');
    Route::get('blog', [BlogController::class, 'index'])->name('site.blog');
    Route::get('blog/{slug}', [BlogController::class, 'show'])->name('site.blog.post');
    Route::get('legal', [LegalController::class, 'index'])->name('site.legal');
    Route::get('legal/consent', [LegalController::class, 'consent'])->name('site.legal.consent');
    Route::get('legal/{slug}', [LegalController::class, 'show'])->name('site.legal.page');

    // A fallback route is tried after every other route, whichever provider registered it and whenever: a later
    // /{locale}/contact is reached without a word here.
    Route::get('{slug}', CmsPageController::class)->fallback()->name('site.page');
});

// Keep it last: of two fallback routes that fit, the first one registered answers.
Route::get('{sitePath}', SiteNotFoundController::class)
    ->where('sitePath', SiteNotFoundController::pattern())
    ->fallback()
    ->name('site.fallback');
