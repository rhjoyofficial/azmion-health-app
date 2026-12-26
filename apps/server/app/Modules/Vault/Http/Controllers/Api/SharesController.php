<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Vault\Actions\Shares\ExtendShare;
use App\Modules\Vault\Actions\Shares\ListShares;
use App\Modules\Vault\Actions\Shares\ShareGuard;
use App\Modules\Vault\Actions\Shares\ShareItemsWithDoctor;
use App\Modules\Vault\Actions\Shares\StopShare;
use App\Modules\Vault\Http\Requests\ExtendShareRequest;
use App\Modules\Vault\Http\Requests\ShareItemsRequest;
use App\Modules\Vault\Http\Resources\ShareResource;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The patient app twin of the web SharesController. The answers hold titles of papers, so no cache may keep them. */
final class SharesController
{
    public function index(Request $request, ShareGuard $guard, ListShares $shares): JsonResponse
    {
        $personId = BindPerson::person($request)->id;
        $guard->authorize(VaultPages::user($request), $personId);
        ['live' => $live, 'ended' => $ended, 'titles' => $titles] = $shares->handle($personId);
        VaultPages::logRead($request);

        return self::answer(['data' => self::rows([...$live, ...$ended], $titles)]);
    }

    public function store(ShareItemsRequest $request, ShareItemsWithDoctor $share): JsonResponse
    {
        $personId = BindPerson::person($request)->id;
        $made = $share->handle(VaultPages::user($request), $personId, $request->itemIds(), $request->doctorId(), $request->end())->shares;

        return self::answer(['data' => self::rows($made, ListShares::titles($personId, $made))], 201);
    }

    public function extend(ExtendShareRequest $request, ExtendShare $extend): JsonResponse
    {
        $personId = BindPerson::person($request)->id;
        $share = $extend->handle(VaultPages::user($request), $personId, (string) $request->route('grant'), $request->end());

        return self::answer(ShareResource::forApi($share, ListShares::titles($personId, [$share])));
    }

    public function destroy(Request $request, StopShare $stop): Response
    {
        $stop->handle(VaultPages::user($request), BindPerson::person($request)->id, (string) $request->route('grant'));

        return response()->noContent();
    }

    /**
     * @param  list<DoctorShare>  $shares
     * @param  array<string, string>  $titles
     * @return list<array<string, string|null>>
     */
    private static function rows(array $shares, array $titles): array
    {
        return array_map(fn (DoctorShare $share): array => ShareResource::forApi($share, $titles), $shares);
    }

    /** @param  array<string, mixed>  $data */
    private static function answer(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private']);
    }
}
