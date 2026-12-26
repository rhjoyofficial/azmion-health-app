<?php

declare(strict_types=1);

namespace App\Http\Errors;

use App\Core\Ui\UiPreferences;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The last page there is: when not even the error page can be made (ErrorPages). It asks nobody and needs nothing, no view, no file
 * of the build, no script, no language file, so it is in both languages and its words are true for every status.
 */
final class PlainErrorPage
{
    /** @param  string|null  $lastPage  after a form: the page it was sent from, a path of ours */
    public static function response(int $status, Request $request, ?string $lastPage): Response
    {
        $isStaff = $request->is('admin', 'admin/*', 'console', 'console/*')
            || in_array($request->route()?->parameter('surface'), UiPreferences::STAFF_SURFACES, true);
        // An empty address is the one that is open.
        $again = htmlspecialchars($lastPage ?? '', ENT_QUOTES);
        $emergency = $isStaff ? '' : <<<'HTML'
            <p lang="bn">বিপদের লক্ষণ থাকলে এখনই <a href="tel:999">999</a> নম্বরে কল করুন বা কাছের হাসপাতালে যান।</p>
            <p lang="en">Danger signs? Call <a href="tel:999">999</a> or go to the nearest hospital now.</p>

            HTML;

        return new Response(<<<HTML
            <!DOCTYPE html>
            <html lang="bn">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$status}</title>
            <style>
            :root { color-scheme: light dark; }
            body { max-width: 34rem; margin: 0 auto; padding: 3rem 1.25rem; font: 1.125rem/1.7 system-ui, sans-serif; }
            a { display: inline-block; min-height: 2.75rem; padding: 0 .25rem; line-height: 2.75rem; }
            </style>
            </head>
            <body>
            <main>
            <h1 lang="bn">এই পাতাটি এখন দেখানো যাচ্ছে না।</h1>
            <p lang="bn">একটু পরে আবার চেষ্টা করুন। <a href="{$again}">আবার চেষ্টা করুন</a></p>
            <h2 lang="en">This page cannot be shown right now.</h2>
            <p lang="en">Please try again in a moment. <a href="{$again}">Try again</a></p>
            {$emergency}</main>
            </body>
            </html>
            HTML, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }
}
