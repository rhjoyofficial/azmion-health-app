<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An area something still uses is never deleted (plan-WP-09 decision 23): a patient, a booking, a helpline, a hospital,
 * a partner, a setting or a scoped grant names it, or areas sit below it. JSON: 409 `area_in_use`; an Inertia form goes
 * back to its page with the words on the field `area`.
 */
final class AreaInUse extends RuntimeException implements ShouldntReport
{
    public const string CODE = 'area_in_use';

    public const string WORDS = 'admin_areas.error.in_use';

    public function __construct()
    {
        parent::__construct(self::CODE);
    }

    public function render(Request $request): Response
    {
        $words = Words::get(self::WORDS);
        if ($request->hasHeader('X-Inertia')) {
            return back(303)->withErrors(['area' => $words]);
        }

        return ProblemDetails::response($request, 409, self::CODE, $words);
    }
}
