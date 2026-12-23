<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Doctors\Support\SpecialitiesPage;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** AD-13, departments, specialities and their prices (plan-WP-11 decisions 25, 26 and 29). */
final class SpecialitiesPageController
{
    public function __invoke(Request $request, SpecialitiesPage $page): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);

        return Inertia::render('admin/specialities/index', $page->props($user));
    }
}
