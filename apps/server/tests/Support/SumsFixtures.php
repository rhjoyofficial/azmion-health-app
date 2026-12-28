<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Actions\Bank\CompareSums;
use App\Modules\Payments\Models\MoneyDifference;
use Illuminate\Support\Facades\DB;

/** What the night would say about our own sums right now (plan-WP-13 decision 42), for the tests that move money. */
final class SumsFixtures
{
    /** @return array{ledger: list<string>, paper: list<string>, unused_waits: list<string>} the open differences: the account and both sums, the paper, the payment */
    public static function found(): array
    {
        app()->forgetScopedInstances();
        expect(app(CompareSums::class)->handle())->toBeTrue();
        $of = static fn (string $kind) => MoneyDifference::query()->where('kind', $kind)->where('status', 'open')->orderBy('id')->get();

        return [
            'ledger' => array_values($of('ledger')->map(static fn (MoneyDifference $one): string => DB::table('ledger_accounts')->where('id', $one->ledger_account_id)->value('code')." list {$one->expected_paisa} books {$one->found_paisa}")->all()),
            'paper' => array_values($of('paper')->pluck('invoice_id')->all()),
            'unused_waits' => array_values($of('unused_waits')->pluck('payment_id')->sort()->all()),
        ];
    }

    /** @param list<string> $waits payments that brought money for nothing over an hour ago and have no refund yet */
    public static function nothing(array $waits = []): array
    {
        sort($waits);

        return ['ledger' => [], 'paper' => [], 'unused_waits' => $waits];
    }
}
