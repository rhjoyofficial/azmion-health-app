<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer to a page or an original PDF whose request is above PHP's own limit (plan-WP-18 decision 13 e). The framework
 * refuses it before any route is chosen, so the address decides here, and nothing is said about whether the upload exists.
 * bootstrap/app.php asks for it before the answer every other address gets.
 */
final class UploadTooLarge
{
    /** Null: not an upload, somebody else answers. */
    public static function render(PostTooLargeException $refused, Request $request): ?Response
    {
        $problem = match (true) {
            self::isFor($request, 'pages') => new VaultProblem('page_too_large', 413, 'file'),
            self::isFor($request, 'original') => new VaultProblem('pdf_not_kept', 413, 'file',
                ['mb' => app(SettingsService::class)->int('vault.pdf_original_max_mb')], 'size'),
            default => null,
        };
        // It happens before SetLocale ran, as in ErrorPages; the API has its language by then.
        if ($problem !== null && ! $request->is('api/*')) {
            app()->setLocale(UiPreferences::for($request)->locale());
        }

        return $problem?->render($request);
    }

    private static function isFor(Request $request, string $what): bool
    {
        return $request->is("app/people/*/vault/uploads/*/{$what}", "api/v1/profiles/*/uploads/*/{$what}");
    }
}
