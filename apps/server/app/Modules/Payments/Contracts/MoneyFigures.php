<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Core\Ledger\Book;
use App\Core\Ledger\BookBalances;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\MovesInTime;
use App\Core\Reports\Span;

/**
 * The money of a time for the dashboard and the reports (plan-WP-24 decision 3), read from the books and from nothing else. Whoever needs a
 * sum of money asks here; no page and no report adds up payments, refunds or shares by itself.
 *
 * What an account is, and what a kind of entry does, stands here once. Money counts on the day its entry was made: a refund of next week
 * leaves this week as it was.
 *
 * @phpstan-import-type Move from MovesInTime
 */
final readonly class MoneyFigures
{
    /** Money of patients that lies with the payment company, in the bank, in a wallet, or on its way back. */
    private const array PURSE = ['1000-bank', '1100-gateway-clearing', '2200-patient-wallet', '2220-patient-wallet-held', '2210-refunds-owed'];

    private const array DUES = ['1200-patient-dues-receivable'];

    private const array DOCTORS = ['2100-doctor-payable-pending', '2110-doctor-payable-available', '2120-doctor-payable-in-payout'];

    private const array PARTNERS = ['2300-partner-payable'];

    /** What we earn and what we bear. */
    private const array OURS = ['2400-token-liability', '4100-platform-fee-revenue', '4110-consult-revenue', '4120-no-show-fee-revenue', '4130-token-breakage',
        '4140-service-commission', '5100-perk-discount-expense', '5105-coupon-promo-expense', '5120-fee-difference-expense', '5130-token-reward-expense',
        '5140-duty-hours', '5150-goodwill'];

    private const array FEES = ['5110-gateway-fee-expense'];

    /** Somebody pays for something. */
    private const array COMES = [EntryKind::CheckoutSettled, EntryKind::ServiceOrder, EntryKind::DueSettled, EntryKind::NoShowFee];

    /** Something is given to a patient, or taken back from them. */
    private const array GOES = [EntryKind::Refund, EntryKind::WalletAdjusted, EntryKind::DueWaived];

    /** Another doctor: a difference is paid, or it goes back. The side of the line says which. */
    private const array EITHER = [EntryKind::FeeDifference];

    /** Between a doctor and us, no patient in it. */
    private const array INSIDE = [EntryKind::FeeSplit, EntryKind::ShiftPay];

    /** The bank and the doctors: their part was counted when they earned it. */
    private const array PAYOUTS = [EntryKind::PayoutApproved, EntryKind::PayoutPaid, EntryKind::PayoutFailed];

    /** From one pocket to another, the settlement of the payment company, and the token book: nothing of a price. */
    private const array POCKETS = [EntryKind::EarningsReleased, EntryKind::GatewaySettlement, EntryKind::WalletTopup, EntryKind::WalletHeld, EntryKind::WalletReleased,
        EntryKind::PaymentUnused, EntryKind::RefundSent, EntryKind::WalletPayout, EntryKind::WalletPayoutSent, EntryKind::WalletPayoutFailed,
        EntryKind::TokenEarn, EntryKind::TokenExpire, EntryKind::InviteReward,
        // Never met: MovesInTime gives a correction as the entry it takes back.
        EntryKind::Correction];

    /**
     * The speciality of the booking an entry belongs to. An entry without a booking (goodwill, duty hours, an order at a partner) has none,
     * and so has a refund by hand that only closed a due.
     */
    private const string FIELD = <<<'SQL'
        SELECT b.speciality_id FROM bookings b WHERE b.id = CASE s.source_type
            WHEN 'booking' THEN s.source_id
            WHEN 'checkout' THEN (SELECT c.purpose_id FROM checkouts c WHERE c.id = s.source_id AND c.purpose_type = 'booking')
            WHEN 'booking_intervention' THEN (SELECT i.booking_id FROM booking_interventions i WHERE i.id = s.source_id)
            WHEN 'patient_due' THEN (SELECT d.booking_id FROM patient_dues d WHERE d.id = s.source_id)
            WHEN 'refund_by_hand' THEN (SELECT r.booking_id FROM refunds r WHERE r.debt_entry_id = s.id LIMIT 1)
        END
        SQL;

    /** Why it went back. An entry names no refund when nothing had to be sent, for example when only a due was closed or given up. */
    private const string REASON = 'SELECT r.reason_code FROM refunds r WHERE r.debt_entry_id = s.id ORDER BY r.id LIMIT 1';

    public function __construct(private MovesInTime $moves, private BookBalances $balances) {}

    public function of(Span $span): MoneySums
    {
        return self::sums($this->read($span));
    }

    /** @return array<string, MoneySums> day => its money; a day on which nothing moved is not in it */
    public function byDay(Span $span): array
    {
        $days = [];
        foreach ($this->read($span, byDay: true) as $move) {
            $days[(string) $move['day']][] = $move;
        }

        return array_map(self::sums(...), $days);
    }

    /** @return list<array{day: string, field: string|null, sums: MoneySums}> by day; `field` is the id of a speciality, null at the end of a day */
    public function byField(Span $span): array
    {
        $rows = [];
        foreach ($this->read($span, byDay: true, label: self::FIELD) as $move) {
            $rows["{$move['day']} {$move['label']}"][] = $move;
        }

        return array_values(array_map(static fn (array $moves): array => ['day' => (string) $moves[0]['day'], 'field' => $moves[0]['label'], 'sums' => self::sums($moves)], $rows));
    }

    /** @return list<array{day: string, reason: string|null, backTaka: int}> what went back to patients, by day and reason; null: no refund stands behind it */
    public function backByReason(Span $span): array
    {
        $rows = [];
        foreach ($this->read($span, byDay: true, label: self::REASON) as $move) {
            $rows["{$move['day']} {$move['label']}"][] = $move;
        }
        $rows = array_map(static fn (array $moves): array => ['day' => (string) $moves[0]['day'], 'reason' => $moves[0]['label'], 'backTaka' => self::sums($moves)->backTaka], $rows);

        return array_values(array_filter($rows, static fn (array $row): bool => $row['backTaka'] !== 0));
    }

    /** @return array<string, array{partTaka: int, paidOutTaka: int}> doctor id => their part, and what the bank paid them in this time */
    public function ofDoctors(Span $span): array
    {
        $doctors = [];
        foreach ($this->read($span, byOwner: true) as $move) {
            if (in_array($move['code'], self::DOCTORS, true)) {
                $doctors[(string) $move['owner']][] = $move;
            }
        }
        ksort($doctors, SORT_STRING);

        return array_filter(array_map(static function (array $moves): array {
            $sums = self::sums($moves);

            return ['partTaka' => $sums->doctorsTaka, 'paidOutTaka' => $sums->paidOutTaka];
        }, $doctors), static fn (array $sums): bool => $sums['partTaka'] !== 0 || $sums['paidOutTaka'] !== 0);
    }

    /** @return array{duesTaka: int, walletsTaka: int, toSendBackTaka: int, doctorsTaka: int, partnersTaka: int} what stands open at this moment */
    public function open(): array
    {
        $taka = $this->balances->ofCodes([...self::DUES, ...self::PURSE, ...self::DOCTORS, ...self::PARTNERS]);
        $of = static fn (string ...$codes): int => array_sum(array_intersect_key($taka, array_flip($codes)));

        return [
            'duesTaka' => $of(...self::DUES),
            'walletsTaka' => $of('2200-patient-wallet', '2220-patient-wallet-held'),
            'toSendBackTaka' => $of('2210-refunds-owed'),
            'doctorsTaka' => $of(...self::DOCTORS),
            'partnersTaka' => $of(...self::PARTNERS),
        ];
    }

    /** @return list<string> every account that has a place here */
    public static function accounts(): array
    {
        return [...self::PURSE, ...self::DUES, ...self::DOCTORS, ...self::PARTNERS, ...self::OURS, ...self::FEES];
    }

    /** @return list<string> every kind of entry that has a place here */
    public static function kinds(): array
    {
        return array_map(static fn (EntryKind $kind): string => $kind->value,
            [...self::COMES, ...self::GOES, ...self::EITHER, ...self::INSIDE, ...self::PAYOUTS, ...self::POCKETS]);
    }

    /** @return list<Move> */
    private function read(Span $span, bool $byDay = false, bool $byOwner = false, ?string $label = null): array
    {
        return $this->moves->sums(Book::MoneyBdt, $span->begins(), $span->ends(), $byDay, $byOwner, $label);
    }

    /** @param  list<Move>  $moves */
    private static function sums(array $moves): MoneySums
    {
        $paid = $back = $owed = $doctors = $partners = $ours = $fees = $paidOut = 0;
        foreach ($moves as ['kind' => $kind, 'code' => $code, 'debit' => $debit, 'credit' => $credit]) {
            if (in_array($code, self::FEES, true)) {
                $fees += $debit - $credit;
            } elseif (in_array($kind, self::PAYOUTS, true)) {
                $paidOut += in_array($code, self::DOCTORS, true) ? $debit - $credit : 0;
            } elseif (in_array($kind, self::POCKETS, true)) {
                continue;
            } elseif (in_array($code, self::PURSE, true)) {
                $paid += match (true) {
                    in_array($kind, self::EITHER, true) => $debit,
                    in_array($kind, self::GOES, true) => 0,
                    default => $debit - $credit,
                };
                $back += match (true) {
                    in_array($kind, self::EITHER, true) => $credit,
                    in_array($kind, self::GOES, true) => $credit - $debit,
                    default => 0,
                };
            } else {
                $owed += in_array($code, self::DUES, true) ? $debit - $credit : 0;
                $doctors += in_array($code, self::DOCTORS, true) ? $credit - $debit : 0;
                $partners += in_array($code, self::PARTNERS, true) ? $credit - $debit : 0;
                $ours += in_array($code, self::OURS, true) ? $credit - $debit : 0;
            }
        }

        return new MoneySums($paid, $back, $owed, $doctors, $partners, $ours, $fees, $paidOut);
    }
}
