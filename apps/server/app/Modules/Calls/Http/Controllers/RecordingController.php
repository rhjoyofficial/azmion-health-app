<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Http\Support\PressPlay;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Support\FilmPiece;
use App\Modules\Calls\Support\MayWatch;
use App\Modules\Calls\Support\Viewings;
use App\Modules\Calls\Support\WatchPass;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The recording of a consult for the patient's side and for its doctor (plan-WP-16 decisions 30 to 35). Whoever may not watch gets the
 * same 404 as for a consult that does not exist.
 */
final class RecordingController
{
    public function __construct(private readonly MayWatch $may, private readonly Viewings $viewings, private readonly RecordingBasis $requests) {}

    public function show(Request $request, Clock $clock, AdminSurfacePrompts $prompts): Response
    {
        $isDoctor = $request->routeIs('console.*');
        [$user, $consult, $recording, $pass] = $this->asked($request, mayBeOver: true);
        $props = [
            'consultId' => $consult->id,
            'startedAt' => ($consult->started_at ?? $recording->started_at)?->toIso8601String(),
            'isWhole' => $recording->status === 'ready',
            'gapSeconds' => (int) ceil($recording->gap_ms / 1000),
            'hasPicture' => $recording->mode === 'audio_video' && ($recording->video_retention_until?->greaterThan($clock->now()) ?? true),
            'watchUntil' => $isDoctor ? null : ($pass === null ? $recording->patient_replay_until : $pass->until)?->toIso8601String(),
            'copy' => $pass === null ? 'none' : PressPlay::stateOf($recording, $pass->kind),
            'request' => $isDoctor ? null : $this->requests->latestOf($user, $recording->id),
            'stepUp' => $prompts->stepUpOf($user),
            'urls' => ['play' => $pass === null ? null : self::path($request, ''), 'close' => self::path($request, '/close'), 'request' => $isDoctor || $pass !== null ? null : self::path($request, '/request')],
        ];

        return $isDoctor ? Inertia::render('console/recordings/show', $props)->toResponse($request) : AuthPages::render('patient/recordings/show', $props)->toResponse($request);
    }

    public function play(Request $request, PressPlay $press): JsonResponse
    {
        [$user, , $recording, $pass] = $this->asked($request);

        return $press->answer($request, $user, $recording, $pass, $request->routeIs('console.*') ? 'console.media.recordings.play' : 'app.media.recordings.play');
    }

    /** The page was closed. Whoever has no open viewing gets the same answer. */
    public function close(Request $request): JsonResponse
    {
        [$user, , $recording] = $this->asked($request);
        $viewing = $this->viewings->open($user, $recording->id);
        if ($viewing !== null) {
            $this->viewings->end($viewing);
        }

        return new JsonResponse(null, 204);
    }

    public function piece(Request $request, string $file, FilmPiece $piece): Response
    {
        return $piece->answer($request, $this->user($request), $file);
    }

    /** @return ($mayBeOver is true ? array{User, Consult, Recording, WatchPass|null} : array{User, Consult, Recording, WatchPass}) */
    private function asked(Request $request, bool $mayBeOver = false): array
    {
        $user = $this->user($request);
        $consult = Consult::query()->find(strtolower((string) $request->route('consult')));
        $recording = $consult === null ? null : Recording::query()->where('consult_id', $consult->id)->first();
        $isDoctor = $request->routeIs('console.*');
        $pass = match (true) {
            $recording === null => null,
            $isDoctor => $this->may->asDoctor($user, $recording),
            $consult->person_id !== strtolower((string) $request->route('person')) => null,
            default => $this->may->asPatientSide($user, $recording),
        };

        $isOver = $mayBeOver && ! $isDoctor && $recording !== null && $consult->person_id === strtolower((string) $request->route('person')) && $this->may->isPatientSide($user, $recording);

        return $consult === null || $recording === null || ($pass === null && ! $isOver) ? throw new NotFoundHttpException : [$user, $consult, $recording, $pass];
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }

    private static function path(Request $request, string $end): string
    {
        return PublicUrl::to('/'.$request->path().$end);
    }
}
