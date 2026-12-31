<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Models\User;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Support\Str;

/** The call of a consult as one part of the doctor's workspace (plan-WP-19 decision 4), for a module that may not use the Calls models. */
final readonly class DoctorsCall
{
    public function __construct(private MayEnter $mayEnter, private CallPage $page) {}

    /** @return array<string, mixed>|null CallPage; null: this login may not enter as the doctor now, so the part is not there */
    public function of(User $doctor, string $consultId): ?array
    {
        $consult = Str::isUuid($consultId) ? Consult::query()->find($consultId) : null;

        return $consult === null || $this->mayEnter->role($doctor, $consult) !== CallRole::Doctor
            ? null : $this->page->of($doctor, $consult, CallRole::Doctor, CallDoors::Doctor);
    }
}
