<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Core\Http\ETag;
use App\Modules\DoctorPortal\Actions\Notes\CorrectNote;
use App\Modules\DoctorPortal\Actions\Notes\ReadNotes;
use App\Modules\DoctorPortal\Actions\Notes\SaveNote;
use App\Modules\DoctorPortal\Http\Requests\NoteRequest;
use App\Modules\DoctorPortal\Support\NoteState;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The notes of the workspace: every answer is the notes as they stand now. */
final class NotesController
{
    public function show(Request $request, string $consult, ReadNotes $read): JsonResponse
    {
        return self::answer($read->handle(SignedInUser::of($request), strtolower($consult)));
    }

    public function save(NoteRequest $request, string $consult, SaveNote $save): JsonResponse
    {
        return self::answer($save->handle(SignedInUser::of($request), strtolower($consult), $request->note(), ETag::sent($request)));
    }

    public function correct(NoteRequest $request, string $consult, CorrectNote $correct): JsonResponse
    {
        return self::answer($correct->handle(SignedInUser::of($request), strtolower($consult), $request->note(), $request->reason(), ETag::sent($request)));
    }

    private static function answer(NoteState $state): JsonResponse
    {
        return new JsonResponse($state->toArray(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
