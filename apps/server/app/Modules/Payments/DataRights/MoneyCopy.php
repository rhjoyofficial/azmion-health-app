<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Core\Ledger\OwnerEntries;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\WalletBalance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The money in the copy of somebody's data (plan-WP-13 decision 48): what was paid for them and what they paid, with the number, the day,
 * the sum and the state, and nothing else. So a person who left a family finds their own payments of before and learns nothing about whom
 * or what they were for, and nobody reads who paid for them. What it bought stands with the bookings.
 *
 * What the office wrote about a payer is in no copy: why it decided about a held payment, why it asked a second person, why a due was
 * let go. Only our answer to them is.
 */
final class MoneyCopy
{
    public function __construct(private readonly WalletBalance $wallet, private readonly OwnerEntries $entries) {}

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $login = DB::table('persons')->where('id', $personId)->value('user_id');
        $login = is_string($login) ? $login : null;
        $baskets = Checkout::query()->select('id')->where(static fn (Builder $query) => $query->where('person_id', $personId)->when($login !== null, static fn (Builder $also) => $also->orWhere('payer_user_id', $login)));

        foreach (Payment::query()->whereIn('checkout_id', $baskets)->whereIn('status', PaymentStatus::HAS_MONEY)->orderBy('created_at')->orderBy('id')->get() as $one) {
            $part->line('money_payment', $one->tran_id, SectionPart::day($one->validated_at ?? $one->created_at), self::taka($one->amount_taka), SectionPart::word("money_payment.{$one->status}"));
        }
        foreach (Refund::lastTries()->whereIn('checkout_id', $baskets)->orderBy('created_at')->orderBy('id')->get() as $one) {
            $part->line('money_refund', SectionPart::day($one->created_at), self::taka($one->amount_taka), SectionPart::word("money_refund_to.{$one->destination}"), SectionPart::word("money_refund.{$one->status}"));
        }
        foreach (PatientDue::query()->where(static fn (Builder $query) => $query->where('person_id', $personId)->when($login !== null, static fn (Builder $also) => $also->orWhere('payer_user_id', $login)))
            ->orderBy('created_at')->orderBy('id')->get() as $one) {
            $part->line('money_due', SectionPart::day($one->created_at), self::taka($one->amount_taka), SectionPart::word("money_due.{$one->status}"));
        }
        foreach (Invoice::query()->whereIn('checkout_id', $baskets)->orderBy('issued_at')->orderBy('id')->get() as $one) {
            $part->line('money_paper', SectionPart::word("money_paper.{$one->kind}"), $one->number, SectionPart::day($one->issued_at), self::taka($one->total_taka));
        }
        if ($login !== null) {
            $this->wallet($part, $login);
            $this->requests($part, $login);
        }

        $bundle->put($key, $part->toArray());
    }

    private function wallet(SectionPart $part, string $login): void
    {
        $moves = $this->entries->all(Postings::WALLET, $login);
        if ($moves === []) {
            return;
        }
        foreach ($moves as $move) {
            $part->line('money_wallet_move', SectionPart::day($move['at']), ($move['taka'] < 0 ? '-' : '+').self::taka(abs($move['taka'])));
        }
        $part->line('money_wallet', self::taka($this->wallet->free($login)));
        if (($held = $this->wallet->held($login)) > 0) {
            $part->line('money_wallet_held', self::taka($held));
        }
        foreach (WalletPayout::query()->where('user_id', $login)->orderBy('created_at')->orderBy('id')->get() as $one) {
            // Their own account, as long as it still stands there.
            $to = $one->payment_id !== null ? [SectionPart::word('money_wallet_out_to.card')] : [SectionPart::word('money_wallet_out_to.account'), $one->account_name, $one->account_enc ?? '**** '.$one->account_last4];
            $part->line('money_wallet_out', SectionPart::day($one->created_at), self::taka($one->amount_taka), SectionPart::word($one->returned_at === null ? "money_wallet_out.{$one->status}" : 'money_wallet_out.returned'), ...$to);
        }
    }

    /** The words of a request go into the copy of whoever wrote them, our answer into the copy of the payer. */
    private function requests(SectionPart $part, string $login): void
    {
        foreach (RefundRequest::query()->where(static fn (Builder $query) => $query->where('asked_by', $login)->orWhere('for_user_id', $login))->orderBy('created_at')->orderBy('id')->get() as $request) {
            $part->line('refund_request', SectionPart::day($request->created_at), SectionPart::word("refund_request.{$request->status}"), $request->asked_by === $login ? $request->reason : null);
            $part->line('refund_request_answer', $request->for_user_id === $login ? $request->answer : null);
        }
    }

    private static function taka(int $taka): string
    {
        return '৳'.$taka;
    }
}
