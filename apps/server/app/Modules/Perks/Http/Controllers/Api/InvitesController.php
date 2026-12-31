<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Perks\Actions\RedeemInvite;
use App\Modules\Perks\Http\Requests\RedeemInviteRequest;
use App\Modules\Perks\Support\TokenPages;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/** The own invite code with two numbers that move once a month, and the code of whoever invited me (plan-WP-14 decision 7). */
final class InvitesController
{
    private const array PRIVATE = ['Cache-Control' => 'no-store, private'];

    public function show(#[CurrentUser] User $user, TokenPages $pages): JsonResponse
    {
        return new JsonResponse(['data' => $pages->invites($user->id)], headers: self::PRIVATE);
    }

    public function redeem(RedeemInviteRequest $request, #[CurrentUser] User $user, RedeemInvite $redeem): JsonResponse
    {
        $redeem->handle($user, $request->code(), DeviceInfo::fromRequest($request, Surface::PatientApp)->fingerprintHash);

        return new JsonResponse(['data' => ['taken' => true]], 201, self::PRIVATE);
    }
}
