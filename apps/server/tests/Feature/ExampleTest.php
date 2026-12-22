<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

test('returns a successful response', function () {
    // `/` is the website's redirect now (plan-WP-10 decision 5): a page of the web group stands in.
    Route::middleware('web')->get('/_ui-test/page', fn () => Inertia::render('website/error'));

    $response = $this->get('/_ui-test/page');

    $response->assertOk();
});
