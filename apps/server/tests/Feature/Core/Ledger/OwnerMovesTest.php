<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\OwnerMoves;
use App\Core\Time\TestClock;
use Illuminate\Support\Str;
use Tests\Support\PayFixtures as Pay;

it('reads the moves of one owner on the side of the account: above 0 when the balance grew, oldest first', function (): void {
    $clock = TestClock::install('2027-01-15 06:00:00');
    Pay::books();
    [$anna, $ben] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $accounts = app(LedgerAccounts::class);
    $post = function (string $owner, int $due, int $wallet) use ($accounts): void {
        [$owes, $has] = [$accounts->forOwner('1200-patient-dues-receivable', 'user', $owner), $accounts->forOwner('2200-patient-wallet', 'user', $owner)];
        app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::DueSettled, 'test', (string) Str::uuid7(), $due > 0
            ? [JournalLine::debit($owes, $due), JournalLine::credit($has, $wallet)] : [JournalLine::debit($has, -$wallet), JournalLine::credit($owes, -$due)]);
    };
    $post($anna, 300, 300);
    $clock->advance('1 day');
    $post($anna, -100, -100);
    $post($ben, 50, 50);
    $moves = app(OwnerMoves::class);

    // One account grows with debits, the other with credits.
    expect(array_column($moves->of('1200-patient-dues-receivable', $anna), 'amount'))->toBe([300, -100])
        ->and(array_column($moves->of('2200-patient-wallet', $anna), 'amount'))->toBe([300, -100])
        ->and($moves->of('2220-patient-wallet-held', $anna))->toBe([])
        ->and($moves->accountsOf('user', $anna))->toBe(2)->and($moves->accountsOf('doctor', $anna))->toBe(0);
});
