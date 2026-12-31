<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\DoctorPortal\Actions\Emergency\AskEmergencyAccess;
use App\Modules\DoctorPortal\Actions\Emergency\OpenEmergencyAccess;
use App\Modules\DoctorPortal\Actions\Emergency\ReadInEmergency;
use App\Modules\DoctorPortal\Http\Requests\EmergencyAccessRequest;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Support\StepUpPrompt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Emergency access of a doctor on duty (plan-WP-19 decision 22): the question with the reason, and the record behind the open window. Only
 * for reading: no download and no print, and nothing of it is kept in the browser.
 */
final class EmergencyAccessController
{
    public function __construct(private readonly ReadInEmergency $read) {}

    public function ask(EmergencyAccessRequest $request, AskEmergencyAccess $ask, SettingsService $settings, StepUpPrompt $stepUp): Response|RedirectResponse
    {
        $user = SignedInUser::of($request);
        $open = $ask->handle($user, $request->place(), $request->placeId());
        if ($open !== null) {
            return new RedirectResponse("/console/emergency-access/{$open}", 303);
        }

        return Inertia::render('console/emergency/ask', [
            'place' => $request->place()->value,
            'placeId' => $request->placeId(),
            'minutes' => $settings->int('access.emergency_minutes'),
            'reasonMin' => OpenEmergencyAccess::REASON_MIN,
            'reasonMax' => OpenEmergencyAccess::REASON_MAX,
            'openUrl' => '/console/emergency-access',
            'stepUp' => $stepUp->for($user),
            'problem' => AuthPages::problem($request),
        ]);
    }

    public function store(EmergencyAccessRequest $request, OpenEmergencyAccess $open): RedirectResponse
    {
        $access = $open->handle(SignedInUser::of($request), $request->place(), $request->placeId(), (string) $request->string('reason'));

        return new RedirectResponse("/console/emergency-access/{$access}", 303);
    }

    public function show(Request $request, string $access, Clock $clock): Response
    {
        $window = $this->read->window(SignedInUser::of($request), $access);

        return Inertia::render('console/emergency/show', [
            'expiresAt' => $window->expiresAt->toIso8601String(),
            'secondsLeft' => max(0, (int) floor($clock->now()->diffInSeconds($window->expiresAt))),
            'historyUrl' => "/console/emergency-access/{$window->id}/history",
        ]);
    }

    public function history(Request $request, string $access): JsonResponse
    {
        return self::answer($this->read->handle(SignedInUser::of($request), $access, ListQuery::from($request)));
    }

    /** @param  'prescriptions'|'notes'|'papers'  $part  held by the route */
    public function more(Request $request, string $access, string $part): JsonResponse
    {
        return self::answer($this->read->more(SignedInUser::of($request), $access, $part, ListQuery::from($request)));
    }

    public function prescription(Request $request, string $access, string $prescription): JsonResponse
    {
        return self::answer($this->read->prescription(SignedInUser::of($request), $access, strtolower($prescription)));
    }

    public function paper(Request $request, string $access, string $item): JsonResponse
    {
        return self::answer($this->read->paper(SignedInUser::of($request), $access, strtolower($item)));
    }

    /** @param  array<string, mixed>  $data */
    private static function answer(array $data): JsonResponse
    {
        return new JsonResponse($data, 200, ['Cache-Control' => 'no-store, private']);
    }
}
