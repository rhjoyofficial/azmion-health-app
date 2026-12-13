<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Ui\SharedUiProps;
use Illuminate\Http\Request;
use Inertia\Middleware;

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
     * The shared props, as an allow-list (plan-WP-06 decision 33, R2): `errors` from Inertia, the rest
     * from SharedUiProps. A PHP test pins the exact key set.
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
