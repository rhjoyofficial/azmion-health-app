<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Read by the server before any page renders and allow-listed there (plan-WP-06 R23); none holds a secret.
        $middleware->encryptCookies(except: ['appearance', 'locale', 'dorodi_sidebar', 'dorodi_large_text', 'dorodi_low_data']);

        // A guest is sent to the sign-in page of the surface asked for (plan-WP-07 decision 6, R5).
        $middleware->redirectGuestsTo(fn (Request $request): string => match (true) {
            $request->is('console', 'console/*') => '/console/sign-in',
            $request->is('admin', 'admin/*') => '/admin/sign-in',
            default => '/app/sign-in',
        });

        $middleware->web(append: [
            HandleAppearance::class,
            SetLocale::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
