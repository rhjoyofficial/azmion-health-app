<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Core\Http\StaleWrite;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The level changed since the page was loaded (plan-WP-09 decision 4): set(), clear() or cancel() was given the
 * settings.version the page showed and found another one after the write lock and the row lock. Nothing was written.
 * It answers with the one stale save of decision 53 (`StaleWrite::response()`: 409 `stale_write`, and for an Inertia
 * form a visit back to the page with fresh values). Expected, not a fault: never reported.
 */
final class SettingChangedMeanwhile extends RuntimeException implements ShouldntReport
{
    public static function at(string $key, int $expected, int $found): self
    {
        return new self("{$key}: the page showed version {$expected}, the level is at version {$found}");
    }

    public function render(Request $request): JsonResponse
    {
        return StaleWrite::response($request);
    }
}
