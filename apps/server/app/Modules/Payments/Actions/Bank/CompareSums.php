<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Bank;

use App\Core\Ledger\BalanceAudit;
use App\Core\Ledger\LedgerAccounts;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Support\Differences;
use App\Modules\Payments\Support\SumLists;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Holds our own sums against each other (plan-WP-13 decision 42): every balance against its lines, nine accounts against the lists that
 * explain them, unused money that waits, papers whose lines do not add up. It reads and lists; it books nothing.
 *
 * An account has one row, whichever check found it wrong, and it goes off the list only when every check has run and found it right.
 */
final class CompareSums
{
    public function __construct(
        private readonly BalanceAudit $audit,
        private readonly SumLists $lists,
        private readonly LedgerAccounts $accounts,
        private readonly Differences $differences,
    ) {}

    /** @return bool every check has run */
    public function handle(): bool
    {
        // Each for itself: one that fails is reported, and the others still run.
        $isAccounts = $this->check(fn () => $this->accounts());
        $isWaits = $this->check(fn () => $this->unusedWaits());
        $isPapers = $this->check(fn () => $this->papers());

        return $isAccounts && $isWaits && $isPapers;
    }

    private function accounts(): bool
    {
        /** @var array<string, array{expected: int, found: int, checks: list<string>}> $wrong by account */
        $wrong = [];
        $isWhole = $this->check(function () use (&$wrong): void {
            foreach ($this->audit->differences() as $one) {
                $wrong[$one['account_id']] = ['expected' => $one['from_lines'], 'found' => $one['cached'], 'checks' => ['lines']];
            }
        });
        foreach ([SumLists::DUES => $this->lists->dues(...), SumLists::WALLET_HELD => $this->lists->walletHeld(...), SumLists::SHARES => $this->lists->shares(...),
            SumLists::IN_PAYOUT => $this->lists->inPayout(...), SumLists::OWED_BACK => $this->lists->owedBack(...), SumLists::PARTNERS => $this->lists->partners(...),
            SumLists::STEPS => $this->lists->steps(...), SumLists::COUPONS => $this->lists->coupons(...), SumLists::TOKENS => $this->lists->tokens(...)] as $code => $list) {
            $isWhole = $this->check(function () use ($code, $list, &$wrong): void {
                foreach ($list() as $one) {
                    $id = $one['account_id'] ?? $this->accountOf($code, (string) $one['owner_id']);
                    // What the lines say comes first: a balance that is not their sum explains the list too.
                    $wrong[$id] ??= ['expected' => $one['listed'], 'found' => $one['books'], 'checks' => []];
                    $wrong[$id]['checks'][] = 'list';
                }
            }) && $isWhole;
        }
        foreach ($wrong as $id => $one) {
            $this->differences->see(DifferenceKind::Ledger, ['ledger_account_id' => $id], $one['expected'] * 100, $one['found'] * 100, evenIfSolved: true);
            Log::error('payments.books_differ', ['account_id' => $id, 'checks' => $one['checks']]);
        }
        if ($isWhole) {
            $this->differences->goneBut(DifferenceKind::Ledger, 'ledger_account_id', array_keys($wrong));
        }

        return $isWhole;
    }

    private function unusedWaits(): void
    {
        $waits = $this->lists->unusedWaits();
        foreach ($waits as $paymentId => $taka) {
            $this->differences->see(DifferenceKind::UnusedWaits, ['payment_id' => $paymentId], $taka * 100, 0, evenIfSolved: true);
        }
        $this->differences->goneBut(DifferenceKind::UnusedWaits, 'payment_id', array_keys($waits));
    }

    private function papers(): void
    {
        $papers = $this->lists->papers();
        foreach ($papers as $id => $one) {
            $this->differences->see(DifferenceKind::Paper, ['invoice_id' => $id], $one['total'] * 100, $one['lines'] * 100);
        }
        $this->differences->goneBut(DifferenceKind::Paper, 'invoice_id', array_keys($papers));
    }

    /** Somebody stands on a list and never had this account: it is opened, empty, so that the difference has a subject. */
    private function accountOf(string $code, string $ownerId): string
    {
        return $this->accounts->forOwner($code, match ($code) {
            SumLists::DUES, SumLists::WALLET_HELD => 'user',
            SumLists::SHARES, SumLists::IN_PAYOUT => 'doctor',
            SumLists::PARTNERS => 'partner',
            default => throw new LogicException("{$code} has no owners"),
        }, $ownerId);
    }

    /** @param Closure(): (bool|null|void) $check */
    private function check(Closure $check): bool
    {
        try {
            return DB::transaction($check) !== false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
