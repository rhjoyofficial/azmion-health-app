<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Ui\MenuCounts;
use App\Core\Ui\RecoveryCodeNotice;
use App\Core\Ui\SharedUiProps;
use App\Modules\Booking\Http\Support\DoctorNowMenu;
use App\Modules\Support\Actions\Notices\BellCount;
use App\Modules\Vault\Support\DutyAlertWord;
use Closure;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * `notices` (plan-WP-07 decision 14, B-V4, N8) is shared here as a provider, and spent only here: on the final
     * answer, after the parent has had its say, so a page it throws away for a reload (409, stale assets) spends
     * nothing. RecoveryCodeNotice holds the rule.
     */
    public function handle(Request $request, Closure $next): Response
    {
        RecoveryCodeNotice::share();
        MenuCounts::share();
        BellCount::share();
        DutyAlertWord::share();
        DoctorNowMenu::share();

        $response = parent::handle($request, $next);
        RecoveryCodeNotice::spendWhenShown($request, $response);

        return $response;
    }

    /**
     * The shared props, as an allow-list (plan-WP-06 decision 33, R2): `errors` from Inertia, `notices` from
     * RecoveryCodeNotice and `menuCounts` from MenuCounts, `unreadNotices` from
     * BellCount, `dutyAlerts` from DutyAlertWord (see handle), the rest from SharedUiProps. A PHP test pins the exact key set.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            'errors' => parent::share($request)['errors'],
            ...SharedUiProps::share($request),
        ];
    }
}
