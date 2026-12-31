<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Helper;

use App\Models\User;
use App\Modules\AI\Actions\Helper\EndTalk;
use App\Modules\AI\Actions\Helper\OpenTalk;
use App\Modules\AI\Actions\Helper\Pressed;
use App\Modules\AI\Actions\Helper\SendHelperMessage;
use App\Modules\AI\Actions\Helper\SendTalkToDoctor;
use App\Modules\AI\Actions\Helper\SentLine;
use App\Modules\AI\Actions\Helper\ShowTalk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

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

    /** Nothing here has a rule: a rule would say no before the words of a danger are read (SendHelperMessage). */
    public function send(Request $request, string $talk, SendHelperMessage $send, ShowTalk $show): JsonResponse
    {
        $user = self::user($request);
        [$key, $text, $topic, $medicine] = array_map(static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null, [$request->input('clientKey'), $request->input('text'), $request->input('topic'), $request->input('medicine')]);
        $sent = $send->handle($user, $talk, Str::isUuid($key) ? strtolower($key) : (string) Str::uuid7(), $text ?? '',
            $topic === null && $medicine === null ? null : new Pressed($topic, $medicine));

        return new JsonResponse(['talk' => self::after($show, $user, $sent), 'isDanger' => $sent->isDanger, 'isKept' => $sent->isKept], 201, self::NOT_KEPT);
    }

    public function toDoctor(Request $request, string $talk, SendTalkToDoctor $send): JsonResponse
    {
        /** @var array{lines: list<string>} $given */
        $given = $request->validate(['lines' => ['present', 'list', 'max:200'], 'lines.*' => ['bail', 'required', 'string', 'uuid', 'distinct']]);
        $chatId = $send->handle(self::user($request), $talk, array_map(strtolower(...), $given['lines']));

        return new JsonResponse(['id' => $chatId, 'url' => "/app/doctor-chats/{$chatId}"], 201, self::NOT_KEPT);
    }

    public function end(Request $request, string $talk, EndTalk $end): JsonResponse
    {
        $request->validate(['isNotMeant' => ['sometimes', 'boolean']]);
        $end->handle(self::user($request), $talk, $request->boolean('isNotMeant'));

        return new JsonResponse(null, 204, self::NOT_KEPT);
    }

    /** @return array<string, mixed>|null null: the warning goes out although the talk cannot be read; the page has 999 of its own */
    private static function after(ShowTalk $show, User $user, SentLine $sent): ?array
    {
        try {
            return $show->handle($user, $sent->talkId);
        } catch (Throwable $failure) {
            if ($sent->isKept) {
                throw $failure;
            }
            report($failure);

            return null;
        }
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
