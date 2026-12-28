<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\OwnerEntries;
use App\Core\Time\TestClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Core\Ledger\LedgerFixtures as F;

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    F::seedChart();
    [, $this->patient] = F::OWNERS['patient'];
    [, $this->inviter] = F::OWNERS['inviter'];
    /** @param list<JournalLine> $lines */
    $this->post = fn (array $lines): string => app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', (string) Str::uuid7(), $lines)->id;
});

it('says for each entry what it put on the account of this owner, on its normal side', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $dues = F::account('1200-patient-dues-receivable', 'patient');
    $theirs = F::account('1200-patient-dues-receivable', 'inviter');
    $wallet = F::account('2200-patient-wallet', 'patient');

    // An open due: it is owed to us, so it grows with a debit. Two lines of one entry on one account count together.
    $open = ($this->post)([JournalLine::debit($dues, 300), JournalLine::debit($dues, 50), JournalLine::credit($clearing, 350)]);
    ($this->post)([JournalLine::debit($theirs, 130), JournalLine::credit($clearing, 130)]);
    // A due of this owner and one of another in the same entry, and money in the wallet beside them.
    $netted = ($this->post)([JournalLine::debit($clearing, 420), JournalLine::credit($dues, 200), JournalLine::credit($theirs, 120), JournalLine::credit($wallet, 100)]);
    $other = ($this->post)([JournalLine::debit($clearing, 10), JournalLine::credit($theirs, 10)]);
    $all = [$open, $netted, $other, (string) Str::uuid7()];
    $entries = app(OwnerEntries::class);

    // An entry that does not touch the account is not in the answer.
    expect($entries->on('1200-patient-dues-receivable', $this->patient, $all))->toBe([$open => 350, $netted => -200])
        ->and($entries->on('1200-patient-dues-receivable', $this->inviter, $all))->toBe([$netted => -120, $other => -10])
        // What we owe grows with a credit.
        ->and($entries->on('2200-patient-wallet', $this->patient, $all))->toBe([$netted => 100])
        ->and($entries->on('1200-patient-dues-receivable', $this->patient, [$netted]))->toBe([$netted => -200])
        ->and($entries->on('1200-patient-dues-receivable', (string) Str::uuid7(), $all))->toBe([]);
});

it('asks once for all entries, and not at all for none', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $dues = F::account('1200-patient-dues-receivable', 'patient');
    $ids = array_map(fn (int $taka): string => ($this->post)([JournalLine::debit($dues, $taka), JournalLine::credit($clearing, $taka)]), [10, 20, 30]);
    DB::enableQueryLog();

    expect(app(OwnerEntries::class)->on('1200-patient-dues-receivable', $this->patient, $ids))->toHaveCount(3)
        ->and(DB::getQueryLog())->toHaveCount(1)
        ->and(app(OwnerEntries::class)->on('1200-patient-dues-receivable', $this->patient, []))->toBe([])
        ->and(DB::getQueryLog())->toHaveCount(1);
});

it('refuses an account that belongs to nobody in particular', function (): void {
    expect(fn () => app(OwnerEntries::class)->on('1100-gateway-clearing', $this->patient, [(string) Str::uuid7()]))->toThrow(InvalidArgumentException::class);
});
