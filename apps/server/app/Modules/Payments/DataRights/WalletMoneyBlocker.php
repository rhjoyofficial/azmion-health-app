<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\ErasureBlocker;
use App\Modules\Payments\Support\WalletBalance;
use Illuminate\Support\Facades\DB;

/** Nobody is deleted while we owe them the money in their wallet (plan-WP-13 decision 48). */
final class WalletMoneyBlocker implements ErasureBlocker
{
    public const string WORD = 'wallet_balance';

    public function __construct(private readonly WalletBalance $wallet) {}

    public function blocks(string $personId): ?string
    {
        $login = DB::table('persons')->where('id', $personId)->value('user_id');

        return is_string($login) && $this->wallet->free($login) + $this->wallet->held($login) !== 0 ? self::WORD : null;
    }
}
