<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Api;

use App\Models\User;
use App\Modules\AI\Actions\Helper\EndTalk;
use App\Modules\AI\Actions\Helper\OpenTalk;
use App\Modules\AI\Actions\Helper\SendTalkToDoctor;
use App\Modules\AI\Actions\Helper\ShowTalk;
use App\Modules\AI\Actions\Helper\StartHelper;
use App\Modules\AI\Http\Support\HelperInput;
use App\Modules\Support\Support\SnakeKeys;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The helper for the apps (spec/05 M12, plan-WP-21 "Routes"): the Actions of the website, so the same rights and the same warnings. */
final class HelperTalksController
{
    private const array NOT_KEPT = ['Cache-Control' => 'no-store, private'];

    public function start(Request $request, #[CurrentUser] User $user, StartHelper $start): JsonResponse
    {
        return self::shown($start->handle($user, self::person($request)));
    }

    public function open(Request $request, #[CurrentUser] User $user, OpenTalk $open, ShowTalk $show): JsonResponse
    {
        return self::shown($show->handle($user, $open->handle($user, self::person($request))->id), 201);
    }

    public function show(Request $request, string $talk, #[CurrentUser] User $user, ShowTalk $show): JsonResponse
    {
        $request->validate(['before' => ['bail', 'nullable', 'string', 'uuid']]);

        return self::shown($show->handle($user, $talk, $request->filled('before') ? strtolower($request->string('before')->toString()) : null));
    }

    public function send(Request $request, string $talk, #[CurrentUser] User $user, HelperInput $input): JsonResponse
    {
        return self::shown($input->send($user, $talk, $request->input('client_key'), $request->input('text'), $request->input('topic'), $request->input('medicine'), $request->input('value')), 201);
    }

    public function toDoctor(Request $request, string $talk, #[CurrentUser] User $user, SendTalkToDoctor $send): JsonResponse
    {
        return self::shown(['id' => $send->handle($user, $talk, HelperInput::lines($request))], 201);
    }

    public function end(Request $request, string $talk, #[CurrentUser] User $user, EndTalk $end): JsonResponse
    {
        $request->validate(['is_not_meant' => ['sometimes', 'boolean']]);
        $end->handle($user, $talk, $request->boolean('is_not_meant'));

        return new JsonResponse(null, 204, self::NOT_KEPT);
    }

    private static function person(Request $request): string
    {
        $request->validate(['person_id' => ['bail', 'required', 'string', 'uuid']]);

        return $request->string('person_id')->toString();
    }

    /** @param  array<string, mixed>  $data */
    private static function shown(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => SnakeKeys::of($data)], $status, self::NOT_KEPT);
    }
}
