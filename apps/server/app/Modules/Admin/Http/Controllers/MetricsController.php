<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Metrics\DailyMetrics;
use App\Modules\Admin\Metrics\ReadTiles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** An administrator has a day counted again (plan-WP-24 decision 4): something was put right that the night had counted. */
final class MetricsController
{
    public function again(string $day, #[CurrentUser] User $staff, ReadTiles $tiles, DailyMetrics $metrics, SettingsService $settings, Clock $clock, AuditLogger $audit): RedirectResponse
    {
        if (! $tiles->isAdmin($staff)) {
            throw new AuthorizationException;
        }
        [$year, $month, $date] = array_map(intval(...), explode('-', $day));
        if (! checkdate($month, $date, $year)) {
            throw new NotFoundHttpException;
        }
        $today = DhakaTime::date($clock->now());
        if ($day >= $today || $day < DhakaTime::date($clock->now()->subDays($settings->int('reports.max_days')))) {
            throw ValidationException::withMessages(['day' => [Words::get('staff_home.again.wrong_day')]]);
        }
        $metrics->store($day);
        $audit->audit('metrics.counted_again', $staff, reason: $day);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('staff_home.again.done')]);

        return redirect('/admin', 303);
    }
}
