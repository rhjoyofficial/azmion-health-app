<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Modules\DoctorPortal\Actions\Work\ShowWorkspace;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Support\RxAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The workspace of one consult. After the days of reading only the own signed paper is left, on its own page. */
final class WorkController
{
    public function show(Request $request, string $consult, ShowWorkspace $show, RxAccess $prescriptions): Response|RedirectResponse
    {
        $doctor = SignedInUser::of($request);
        $late = $prescriptions->paperAfterTheDays($doctor, strtolower($consult));
        if ($late !== null) {
            return new RedirectResponse("/console/prescriptions/{$late}");
        }
        $opened = $show->open($doctor, strtolower($consult));

        // Each part comes alone when the page asks for it alone: after a signature the call goes on where it is.
        return Inertia::render('console/work/consult', [
            'consult' => fn (): array => $show->consult($doctor, $opened),
            'call' => fn (): ?array => $show->call($doctor, $opened),
            'writing' => fn (): ?array => $show->writing($doctor, $opened, app()->getLocale()),
            'notes' => fn (): ?array => $show->notes($opened),
        ]);
    }
}
