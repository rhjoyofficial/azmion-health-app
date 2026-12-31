<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Modules\DoctorPortal\Actions\Chats\AnswerChat;
use App\Modules\DoctorPortal\Actions\Chats\ClaimChat;
use App\Modules\DoctorPortal\Actions\Chats\GiveBackChat;
use App\Modules\DoctorPortal\Actions\Chats\ReadInbox;
use App\Modules\Prescriptions\Http\Requests\ReasonRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The inbox of the chats and one chat. The writes answer JSON: typed words stay in the field until the server has them. */
final class ChatsController
{
    public function index(Request $request, ReadInbox $read): Response
    {
        return Inertia::render('console/chats/index', ['inbox' => fn (): array => $read->handle(SignedInUser::of($request)), 'reasonMinChars' => ReasonRequest::minimum()]);
    }

    public function show(Request $request, string $chat, ReadInbox $read): Response
    {
        return Inertia::render('console/chats/show', ['chat' => $read->open(SignedInUser::of($request), $chat)]);
    }

    public function claim(Request $request, string $chat, ClaimChat $claim): JsonResponse
    {
        $claim->handle(SignedInUser::of($request), $chat);

        return self::done(['url' => '/console/chats/'.strtolower($chat)]);
    }

    public function answer(Request $request, string $chat, AnswerChat $answer): JsonResponse
    {
        $text = $request->validate(['text' => ['required', 'string', 'max:4000']])['text'];
        $answer->handle(SignedInUser::of($request), $chat, trim((string) $text));

        return self::done(['ok' => true], 201);
    }

    public function giveBack(Request $request, string $chat, GiveBackChat $back): JsonResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        $back->byDoctor(SignedInUser::of($request), $chat, $reason);

        return self::done(['url' => '/console/chats']);
    }

    public function takeBack(Request $request, string $chat, GiveBackChat $back): JsonResponse
    {
        $reason = $request->validate(['reason' => ReasonRequest::rule()])['reason'];
        $back->bySupervisor(SignedInUser::of($request), $chat, trim((string) $reason));

        return self::done(['url' => '/console/chats']);
    }

    /** @param  array<string, mixed>  $answer */
    private static function done(array $answer, int $status = 200): JsonResponse
    {
        return new JsonResponse($answer, $status, ['Cache-Control' => 'no-store, private']);
    }
}
