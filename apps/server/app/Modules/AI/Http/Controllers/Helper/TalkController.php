<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Helper;

use App\Models\User;
use App\Modules\AI\Actions\Helper\EndTalk;
use App\Modules\AI\Actions\Helper\OpenTalk;
use App\Modules\AI\Actions\Helper\SendTalkToDoctor;
use App\Modules\AI\Actions\Helper\ShowTalk;
use App\Modules\AI\Http\Support\HelperInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The talk of a patient with the helper (HelperTalk and HelperSent in helper-pages.d.ts). Always JSON, never kept by a browser. */
// ShowTalk comes with each request and not with the controller: a controller can outlive a request, and the rights it has read with it.
final class TalkController
{
    private const array NOT_KEPT = ['Cache-Control' => 'no-store, private'];

    public function open(Request $request, OpenTalk $open, ShowTalk $show): JsonResponse
    {
        $request->validate(['person' => ['bail', 'required', 'string', 'uuid']]);
        $user = self::user($request);

        return new JsonResponse($show->handle($user, $open->handle($user, $request->string('person')->toString())->id), 201, self::NOT_KEPT);
    }

    public function show(Request $request, string $talk, ShowTalk $show): JsonResponse
    {
        $request->validate(['before' => ['bail', 'nullable', 'string', 'uuid']]);

        return new JsonResponse($show->handle(self::user($request), $talk, $request->filled('before') ? strtolower($request->string('before')->toString()) : null), 200, self::NOT_KEPT);
    }

    public function send(Request $request, string $talk, HelperInput $input): JsonResponse
    {
        return new JsonResponse($input->send(self::user($request), $talk, $request->input('clientKey'), $request->input('text'), $request->input('topic'), $request->input('medicine'), $request->input('value')), 201, self::NOT_KEPT);
    }

    public function toDoctor(Request $request, string $talk, SendTalkToDoctor $send): JsonResponse
    {
        $chatId = $send->handle(self::user($request), $talk, HelperInput::lines($request));

        return new JsonResponse(['id' => $chatId, 'url' => "/app/doctor-chats/{$chatId}"], 201, self::NOT_KEPT);
    }

    public function end(Request $request, string $talk, EndTalk $end): JsonResponse
    {
        $request->validate(['isNotMeant' => ['sometimes', 'boolean']]);
        $end->handle(self::user($request), $talk, $request->boolean('isNotMeant'));

        return new JsonResponse(null, 204, self::NOT_KEPT);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
