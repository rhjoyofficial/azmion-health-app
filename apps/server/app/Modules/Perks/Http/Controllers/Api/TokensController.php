<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Perks\Support\TokenHistory;
use App\Modules\Perks\Support\TokenPages;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What a login has of us: tokens, where they came from, and its step (plan-WP-14, "API"). Never a consult, a doctor or a rule. */
final class TokensController
{
    private const array PRIVATE = ['Cache-Control' => 'no-store, private'];

    public function show(#[CurrentUser] User $user, TokenPages $pages): JsonResponse
    {
        return new JsonResponse(['data' => $pages->tokens($user->id)], headers: self::PRIVATE);
    }

    public function history(#[CurrentUser] User $user, Request $request, TokenHistory $history): JsonResponse
    {
        return new JsonResponse($history->of($user->id, ListQuery::from($request)), headers: self::PRIVATE);
    }

    public function steps(#[CurrentUser] User $user, TokenPages $pages): JsonResponse
    {
        return new JsonResponse(['data' => $pages->steps($user->id)], headers: self::PRIVATE);
    }
}
