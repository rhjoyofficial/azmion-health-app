<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Calls\Actions\Office\ListConsults;
use App\Modules\Calls\Actions\Office\ShowConsult;
use App\Modules\Calls\Actions\Office\WaitsForOffice;
use App\Modules\Calls\Actions\Room\AnswerEnough;
use App\Modules\Calls\Http\Requests\OfficeEnoughRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The office and the calls (plan-WP-16, routes): the consults of a day, one of them, and what waits for an answer. The keys stand on the routes. */
final class OfficeConsultController
{
    public function index(Request $request, ListConsults $list): Response
    {
        return Inertia::render('admin/consults/index', [
            'consults' => $list->handle($request),
            'waitingUrl' => self::staff($request)->can(BookingPermissions::NO_SHOW_OVERRIDE) ? '/admin/consults/waiting' : null,
        ]);
    }

    public function show(string $consult, ShowConsult $show): Response
    {
        return Inertia::render('admin/consults/show', $show->handle(strtolower($consult)));
    }

    public function waiting(Request $request, WaitsForOffice $waits): Response
    {
        // A notice names one consult; somebody may have answered it meanwhile.
        $asked = $request->query('consult');

        return Inertia::render('admin/consults/waiting', [...$waits->handle(self::staff($request)), 'asked' => is_string($asked) ? strtolower($asked) : null]);
    }

    public function enough(OfficeEnoughRequest $request, string $consult, AnswerEnough $answer): JsonResponse
    {
        $answer->byOffice(self::staff($request), strtolower($consult), $request->boolean('is_enough'), $request->reason());

        return new JsonResponse(['isAnswered' => true], 200, ['Cache-Control' => 'no-store, private']);
    }

    private static function staff(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User && $user->account_kind === 'staff' ? $user : throw new NotFoundHttpException;
    }
}
