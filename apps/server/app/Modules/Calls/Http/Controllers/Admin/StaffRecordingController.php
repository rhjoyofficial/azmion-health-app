<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Http\Support\PressPlay;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\FilmPiece;
use App\Modules\Calls\Support\MayWatch;
use App\Modules\Calls\Support\Viewings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Staff open a recording behind a case, with a reason (plan-WP-16 decision 33). There is no list to look around in. */
final class StaffRecordingController
{
    /** The same press again and again until the copy is ready: each asks MayWatch anew, and only the last one writes a line. */
    public function open(Request $request, string $recording, MayWatch $may, PressPlay $press): JsonResponse
    {
        $asked = $request->validate([
            'case' => ['bail', 'required', 'string', Rule::enum(CaseKind::class)],
            'case_id' => ['bail', 'required', 'uuid'],
            'reason' => ['bail', 'required', 'string', 'min:'.MayWatch::REASON_LETTERS, 'max:500'],
        ]);
        $user = $this->user($request);
        $found = Recording::query()->find($recording) ?? throw new NotFoundHttpException;
        $pass = $may->asStaff($user, $found, CaseKind::from($asked['case']), $asked['case_id'], $asked['reason'])
            ?? throw new CallProblem('case_unknown', 422, 'case_id');

        return $press->answer($request, $user, $found, $pass, $request->routeIs('console.*') ? 'console.media.recordings.play' : 'admin.media.recordings.play');
    }

    public function close(Request $request, string $recording, Viewings $viewings): JsonResponse
    {
        $viewing = $viewings->open($this->user($request), $recording);
        if ($viewing !== null) {
            $viewings->end($viewing);
        }

        return new JsonResponse(null, 204);
    }

    public function piece(Request $request, string $file, FilmPiece $piece): Response
    {
        return $piece->answer($request, $this->user($request), $file);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }
}
