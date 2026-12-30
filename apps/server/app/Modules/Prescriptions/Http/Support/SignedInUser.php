<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Models\User;
use Illuminate\Http\Request;

/** Who is signed in. Whether it is a doctor, and of which consult, is asked by RxAccess. */
final class SignedInUser
{
    public static function of(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
