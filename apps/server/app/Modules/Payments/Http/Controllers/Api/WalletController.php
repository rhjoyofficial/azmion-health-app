<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Http\Controllers\Patient\DuesController;
use App\Modules\Payments\Http\Requests\PayRequest;
use App\Modules\Payments\Http\Support\WalletPages;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Support\FeeDifferencePurpose;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The wallet and the dues of a login for the app: the same facts as on the pages, without the addresses of the website. */
final class WalletController
{
    private const array PRIVATE = ['Cache-Control' => 'no-store, private'];

    public function show(Request $request, WalletPages $pages): JsonResponse
    {
        $facts = $pages->facts(AccountPages::user($request));

        return self::data([
            'free_taka' => $facts['freeTaka'],
            'held_taka' => $facts['heldTaka'],
            'dues_taka' => $facts['out']['dueTaka'],
            'payouts' => array_map(static fn (array $one): array => self::plain($one, 'stopUrl'), $facts['payouts']),
        ]);
    }

    public function entries(Request $request, WalletPages $pages): JsonResponse
    {
        return new JsonResponse($pages->moves(AccountPages::user($request), ListQuery::from($request))->toArray(), headers: self::PRIVATE);
    }

    /** What this login owes; what a child owes is listed for whoever answered for it. */
    public function dues(Request $request): JsonResponse
    {
        $dues = PatientDue::query()->where('payer_user_id', AccountPages::user($request)->id)->where('status', 'open');

        return new JsonResponse(ListQuery::from($request)->defaultSort('-created_at')->cursor($dues)
            ->through(static fn (PatientDue $due): array => self::plain(WalletPages::due($due), 'payUrl'))->toArray(), headers: self::PRIVATE);
    }

    public function pay(PayRequest $request, string $due, StartPayment $start): JsonResponse
    {
        $started = $start->handle(AccountPages::user($request), FeeDifferencePurpose::TYPE, DuesController::row(strtolower($due))->id, $request->useWallet(), $request->totalTaka(), $request->instead());

        return PayController::started($started);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function plain(array $row, string $without): array
    {
        unset($row[$without]);

        return array_combine(array_map(Str::snake(...), array_keys($row)), $row);
    }

    /** @param array<string, mixed> $data */
    private static function data(array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], headers: self::PRIVATE);
    }
}
