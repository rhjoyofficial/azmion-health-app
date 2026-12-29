<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\Models\JournalEntry;
use App\Core\Ledger\OwnerEntries;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Payments\Actions\Wallet\StopWalletPayout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\WalletBalance;
use App\Modules\Payments\Support\WalletOut;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** The wallet of one login and what it still owes (plan-WP-13 decisions 28 to 31), as props of the pages and as facts for the app. */
final class WalletPages
{
    public const string WALLET = '/app/wallet';

    /** So many payouts that have ended stay on the page. */
    private const int ENDED = 5;

    /** More open dues than this stand on the page of dues only. The limit of the setting is far below it. */
    private const int DUES = 20;

    public function __construct(
        private readonly WalletBalance $wallet,
        private readonly WalletOut $out,
        private readonly OwnerEntries $entries,
        private readonly StopWalletPayout $stop,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed> WalletFacts */
    public function facts(User $payer): array
    {
        $most = $this->out->mostTaka($payer->id);
        $dues = PatientDue::query()->where('payer_user_id', $payer->id)->where('status', 'open')->orderBy('created_at')->limit(self::DUES)->get();
        $whyNot = match (true) {
            $this->out->isRunning($payer->id) => 'payout_runs',
            $dues->whereNotNull('in_checkout_id')->isNotEmpty() => 'due_in_basket',
            $most === 0 => $dues->isEmpty() ? 'empty' : 'dues_first',
            default => null,
        };

        return [
            'freeTaka' => $this->wallet->free($payer->id),
            'heldTaka' => $this->wallet->held($payer->id),
            'dues' => array_values($dues->map(self::due(...))->all()),
            'out' => [
                'mostTaka' => $most,
                'dueTaka' => (int) $dues->sum('owed_taka'),
                'cardTaka' => min($most, array_sum($this->out->toCards($payer->id))),
                'waitHours' => $this->settings->int('payouts.bank_change_cooloff_hours'),
                'whyNot' => $whyNot,
                'askUrl' => $whyNot === null ? self::WALLET.'/payouts' : null,
            ],
            'payouts' => $this->payouts($payer),
        ];
    }

    /** @return Paginated<array{id: string, what: string, taka: int, at: string}> of WalletMove, newest first */
    public function moves(User $payer, ListQuery $list): Paginated
    {
        return $list->defaultSort('-id')->cursor($this->entries->query(Postings::WALLET, $payer->id))->through(static function (JournalEntry $entry): array {
            $taka = (int) $entry->getAttribute('put');

            return ['id' => $entry->id, 'what' => self::what($entry, $taka), 'taka' => $taka, 'at' => self::moment($entry->occurred_at)];
        });
    }

    /** @return array<string, mixed> DueRow */
    public static function due(PatientDue $due): array
    {
        $isAtBank = $due->in_checkout_id !== null;

        return ['id' => $due->id, 'taka' => $due->owed_taka, 'at' => self::moment($due->created_at), 'isAtBank' => $isAtBank, 'payUrl' => $isAtBank ? null : PayAddress::due($due->id)];
    }

    /** @return list<array<string, mixed>> of WalletPayoutRow: those on their way, and the last that ended */
    private function payouts(User $payer): array
    {
        $of = static fn (): Builder => WalletPayout::query()->where('user_id', $payer->id)->orderByDesc('created_at')->orderByDesc('id');
        $rows = $of()->whereIn('status', WalletOut::RUNNING)->get()->concat($of()->whereNotIn('status', WalletOut::RUNNING)->limit(self::ENDED)->get());

        return array_values($rows->map(fn (WalletPayout $row): array => [
            'id' => $row->id,
            'state' => $row->returned_at !== null ? 'returned' : $row->status,
            'taka' => $row->amount_taka,
            'lastFour' => $row->account_last4,
            'at' => self::moment($row->created_at),
            'paidAfter' => in_array($row->status, WalletOut::RUNNING, true) && $row->pay_after !== null ? self::moment($row->pay_after) : null,
            'stopUrl' => $this->stop->mayStop($row) ? self::WALLET."/payouts/{$row->id}/stop" : null,
        ])->all());
    }

    /** A plain word for each movement; the page says `payments.wallet.move.<value>`. */
    private static function what(JournalEntry $entry, int $taka): string
    {
        return match ($entry->kind) {
            EntryKind::WalletHeld => 'set_aside',
            EntryKind::WalletReleased => 'came_back',
            EntryKind::CheckoutSettled => 'paid',
            EntryKind::DueSettled => 'due_paid',
            EntryKind::FeeDifference => $taka < 0 ? 'difference_paid' : 'difference_back',
            EntryKind::Refund => 'refund',
            EntryKind::WalletAdjusted => $entry->source_type === 'refund' ? 'refund' : ($taka < 0 ? 'corrected' : 'gift'),
            EntryKind::WalletPayout => 'sent_out',
            EntryKind::WalletPayoutFailed => 'out_came_back',
            default => $taka < 0 ? 'corrected' : 'other',
        };
    }

    private static function moment(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
