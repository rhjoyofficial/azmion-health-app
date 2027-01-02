<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Audit\AuditContext;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\LedgerPoster;
use App\Core\Sample\SampleTally;
use App\Models\User;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Actions\Wallet\AskWalletPayout;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\PayoutAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The sample money (plan-WP-13, "Sample data"): made by the Actions and the practice bank, never by rows. BookingSample pays its bookings
 * at the same till; here comes what the office wants to try.
 *
 * - What the cancelled bookings give back, a payment that is held as risky, one with a wrong sum, one that came twice, and a patient who
 *   asks for money back.
 * - Money in the wallet of the sample patient, and a part of it that they want on a bank account: it waits for finance. An amount still to
 *   pay comes with the consult that goes to a dearer doctor, so with the doctor of WP-19.
 * - A second seed adds nothing: a person who has a booking gets no more.
 * - A reset takes the money of every sample PERSON and login, also what was paid on the pages since, and a hold on the money of a sample
 *   doctor. The books are never emptied: each entry is
 *   reversed, the newest first, so every balance is what it was. Money that did not come from the practice bank stops the reset.
 */
final class MoneySample extends SamplePart
{
    private const array TABLES = ['checkouts', 'payments', 'payment_events', 'refunds', 'refund_requests', 'money_differences', 'doctor_earnings', 'wallet_adjustments', 'wallet_payouts'];

    /** Sample patients of PeopleSample without an office booking => what the bank does with their payment. */
    private const array AT_THE_BANK = [30 => PracticeButton::Risky, 31 => PracticeButton::WrongAmount, 32 => PracticeButton::Twice];

    protected function write(SampleTally $tally): void
    {
        $before = self::counts();
        $till = app(PracticeTill::class);
        if ($till->isOpen()) {
            foreach (self::AT_THE_BANK as $n => $button) {
                $this->atTheBank($till, $n, $button);
            }
            $this->giveBack();
            $this->askForMoneyBack();
            $this->wallet();
        }
        foreach (self::counts() as $table => $count) {
            if ($count > $before[$table]) {
                $tally->add($table, $count - $before[$table]);
            }
        }
    }

    private function atTheBank(PracticeTill $till, int $n, PracticeButton $button): void
    {
        $patient = User::query()->where('email', PeopleSample::patientEmail($n))->where('is_sample', true)->first() ?? throw new RuntimeException('MoneySample needs the sample patients: PeopleSample must run first.');
        $booking = app(BookingSample::class)->toPay($patient, $n);
        if ($booking !== null) {
            $till->pay($patient, $booking, $button);
        }
    }

    /** What the job of the cancelled bookings does: now, so that the pages show it without a running queue. */
    private function giveBack(): void
    {
        $cancelled = DB::table('bookings as b')->join('persons as p', 'p.id', '=', 'b.person_id')->where('p.is_sample', true)->where('b.status', 'cancelled')->whereNotNull('b.checkout_id')->orderBy('b.id')->pluck('b.id');
        foreach ($cancelled as $id) {
            app(SettleBookingDebts::class)->handle((string) $id);
        }
    }

    private function askForMoneyBack(): void
    {
        $caregiver = User::query()->where('email', LoginsSample::email('CG'))->where('is_sample', true)->sole();
        $basket = Checkout::query()->where('payer_user_id', $caregiver->id)->where('status', 'paid')->orderBy('id')->first();
        if ($basket !== null && ! DB::table('refund_requests')->where('checkout_id', $basket->id)->exists()) {
            app(AuditContext::class)->setActingForPersonId(null);
            app(AskRefund::class)->byPayer($caregiver, $basket->id, 'নমুনা অনুরোধ: ভুল করে দুইবার বুক করেছি। এটি পরীক্ষার লেখা।');
        }
    }

    /** Finance puts something in, and the patient asks for a part of it to an account. */
    private function wallet(): void
    {
        [$patient, $finance] = array_map(static fn (string $code): User => User::query()->where('email', LoginsSample::email($code))->where('is_sample', true)->sole(), ['PAT', 'FIN']);
        if (DB::table('wallet_adjustments')->where('user_id', $patient->id)->exists()) {
            return;
        }
        app(AdjustWallet::class)->handle($finance, $patient->id, 'up', 300, 'নমুনা: অপেক্ষার জন্য দুঃখ প্রকাশ। এটি পরীক্ষার লেখা।');
        app(AskWalletPayout::class)->handle($patient, 200, new PayoutAccount('নমুনা রোগী', 'Sample Bank', 'Sample Branch', '0000000000000'));
    }

    protected function remove(SampleTally $tally): void
    {
        $people = DB::table('persons')->select('id')->where('is_sample', true);
        $logins = DB::table('users')->select('id')->where('is_sample', true);
        $ids = static fn (string $table, string $column, mixed $in): array => array_values(DB::table($table)->whereIn($column, $in)->orderByDesc('id')->pluck('id')->map(strval(...))->all());

        $baskets = $ids('checkouts', 'person_id', $people);
        $this->assertOnlyPracticeMoney($baskets);
        $payments = $ids('payments', 'checkout_id', $baskets);
        $refunds = $ids('refunds', 'checkout_id', $baskets);
        $dues = $ids('patient_dues', 'person_id', $people);
        $bookings = $ids('bookings', 'person_id', $people);
        $earnings = $ids('doctor_earnings', 'booking_id', $bookings);
        $approvals = $ids('money_approvals', 'beneficiary_user_id', $logins);
        $papers = $ids('invoices', 'checkout_id', $baskets);
        $payouts = $ids('wallet_payouts', 'user_id', $logins);
        $byHand = $ids('wallet_adjustments', 'user_id', $logins);
        $doctors = DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('u.is_sample', true)->pluck('d.id')->all();
        $hours = array_values(DB::table('doctor_earnings')->where('kind', 'shift')->whereIn('doctor_id', $doctors)->pluck('id')->map(strval(...))->all());
        $requests = $ids('withdrawal_requests', 'doctor_id', $doctors);
        $items = $ids('payout_items', 'doctor_id', $doctors);
        $batches = $this->batches($items);
        $bankFiles = $ids('settlement_imports', 'gateway', [GatewayBinding::PRACTICE]);

        // A refund by hand books under the id of its request, which stands on the refund.
        $causes = array_values(DB::table('refunds')->whereIn('id', $refunds)->pluck('cause_ref')->map(strval(...))->all());
        $interventions = $ids('booking_interventions', 'booking_id', $bookings);
        $lots = $ids('token_lots', 'user_id', $logins);
        $invites = $ids('invite_redemptions', 'invitee_user_id', $logins);
        $givenBack = $ids('perk_returns', 'checkout_id', $baskets);
        // Tokens may come from something that is no basket of theirs, such as the shop.
        $earned = array_values(DB::table('token_lots as l')->join('journal_entries as e', 'e.id', '=', 'l.earned_entry_id')->whereIn('l.id', $lots)->pluck('e.source_id')->map(strval(...))->all());
        $this->reverseEntries([...$baskets, ...$payments, ...$refunds, ...$dues, ...$bookings, ...$earnings, ...$approvals, ...$causes, ...$interventions, ...$payouts, ...$byHand, ...$hours, ...$requests, ...$items, ...$bankFiles,
            ...$lots, ...$earned, ...$givenBack]);

        $files = DB::table('invoices')->whereIn('id', $papers)->whereNotNull('pdf_file_id')->pluck('pdf_file_id')->merge(DB::table('settlement_imports')->whereIn('id', $bankFiles)->pluck('file_id'))->all();
        $this->delete($tally, 'money_differences', static fn (Builder $q) => $q->whereIn('payment_id', $payments)->orWhereIn('refund_id', $refunds)->orWhereIn('invoice_id', $papers)->orWhereIn('wallet_payout_id', $payouts)
            ->orWhereIn('settlement_row_id', DB::table('settlement_rows')->whereIn('import_id', $bankFiles)->select('id')));
        // Its lines go with a file.
        $this->delete($tally, 'settlement_imports', static fn (Builder $q) => $q->whereIn('id', $bankFiles));
        // A request and its item name each other.
        DB::statement('SET CONSTRAINTS withdrawal_requests_payout_item_foreign DEFERRED');
        $this->delete($tally, 'payout_items', static fn (Builder $q) => $q->whereIn('id', $items));
        $this->delete($tally, 'withdrawal_requests', static fn (Builder $q) => $q->whereIn('id', $requests));
        DB::statement('SET CONSTRAINTS withdrawal_requests_payout_item_foreign IMMEDIATE');
        $this->delete($tally, 'payout_runs', static fn (Builder $q) => $q->whereIn('id', $batches));
        $this->delete($tally, 'wallet_payouts', static fn (Builder $q) => $q->whereIn('id', $payouts));
        $this->delete($tally, 'wallet_adjustments', static fn (Builder $q) => $q->whereIn('id', $byHand));
        $this->delete($tally, 'payout_holds', static fn (Builder $q) => $q->whereIn('doctor_id', DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('u.is_sample', true)->select('d.id')));
        $this->delete($tally, 'refund_requests', static fn (Builder $q) => $q->whereIn('checkout_id', $baskets));
        $this->delete($tally, 'invoices', static fn (Builder $q) => $q->whereIn('id', $papers));
        foreach (StoredFile::query()->whereIn('id', $files)->orderBy('id')->get() as $file) {
            app(FileStore::class)->delete($file, 'sample data removed');
        }
        $this->delete($tally, 'files', static fn (Builder $q) => $q->whereIn('id', $files));
        // The doors of the guards ask the parents (2026_12_24_013016), so the children go first; of a chain of tries the last one.
        $this->delete($tally, 'token_holds', static fn (Builder $q) => $q->whereIn('checkout_id', $baskets));
        $this->delete($tally, 'token_lots', static fn (Builder $q) => $q->whereIn('id', $lots));
        $this->delete($tally, 'invite_redemptions', static fn (Builder $q) => $q->whereIn('id', $invites));
        $this->delete($tally, 'invite_codes', static fn (Builder $q) => $q->whereIn('user_id', $logins));
        $this->delete($tally, 'loyalty_status', static fn (Builder $q) => $q->whereIn('user_id', $logins));
        // The token book is looked at here and not at the COMMIT: then the door is shut and the logins are gone.
        DB::statement('SET CONSTRAINTS journal_lines_token_book_check IMMEDIATE');
        DB::statement('SET CONSTRAINTS journal_lines_token_book_check DEFERRED');
        foreach (['perk_credits', 'perk_returns', 'coupon_redemptions'] as $table) {
            $this->delete($tally, $table, static fn (Builder $q) => $q->whereIn('checkout_id', $baskets));
        }
        foreach ($refunds as $id) {
            $this->delete($tally, 'refunds', static fn (Builder $q) => $q->where('id', $id));
        }
        $this->delete($tally, 'payment_events', static fn (Builder $q) => $q->whereIn('payment_id', $payments));
        $this->delete($tally, 'payments', static fn (Builder $q) => $q->whereIn('id', $payments));
        $this->delete($tally, 'doctor_earnings', static fn (Builder $q) => $q->whereIn('id', [...$earnings, ...$hours]));
        $this->delete($tally, 'money_approvals', static fn (Builder $q) => $q->whereIn('id', $approvals));
        DB::table('bookings')->whereIn('checkout_id', $baskets)->update(['checkout_id' => null]);
        $this->delete($tally, 'checkout_lines', static fn (Builder $q) => $q->whereIn('checkout_id', $baskets));
        $this->delete($tally, 'patient_dues', static fn (Builder $q) => $q->whereIn('id', $dues));
        $this->delete($tally, 'checkouts', static fn (Builder $q) => $q->whereIn('id', $baskets));
    }

    /**
     * The batches that are empty without these items. A batch in which a real doctor is paid too cannot lose one: the total of an approved
     * batch never changes, so the database stops the reset there.
     *
     * @param  list<string>  $items
     * @return list<string>
     */
    private function batches(array $items): array
    {
        return array_values(DB::table('payout_runs as r')->where(static fn (Builder $q) => $q
            ->whereIn('r.id', DB::table('payout_items')->whereIn('id', $items)->select('payout_run_id'))
            // A batch that was cancelled has no items left; it goes when a sample login made it.
            ->orWhere(static fn (Builder $empty) => $empty->where('r.status', 'cancelled')->whereIn('r.created_by', DB::table('users')->where('is_sample', true)->select('id'))))
            ->whereNotExists(static fn (Builder $q) => $q->from('payout_items as i')->whereColumn('i.payout_run_id', 'r.id')->whereNotIn('i.id', $items))
            ->pluck('r.id')->map(strval(...))->all());
    }

    /**
     * The sandbox of the real bank counts as real: its money is not ours to forget.
     *
     * @param  list<string>  $baskets
     */
    private function assertOnlyPracticeMoney(array $baskets): void
    {
        $numbers = Payment::query()->toBase()->join('checkouts as c', 'c.id', '=', 'payments.checkout_id')->leftJoin('bookings as b', 'b.id', '=', 'c.purpose_id')
            ->whereIn('payments.checkout_id', $baskets)->where('payments.gateway', '<>', GatewayBinding::PRACTICE)->distinct()->orderBy('number')->selectRaw('coalesce(b.number, c.id::text) AS number')->pluck('number')->all();
        if ($numbers !== []) {
            throw new RuntimeException(sprintf('Nothing was removed: the payment of %s went to the bank and not to the practice bank, and a reset never removes such money. Bookings: %s. '
                .'A website that uses the test system of the bank cannot be reset; on a local machine, start with an empty database instead (migrate:fresh, db:seed, sample:seed).',
                count($numbers) === 1 ? '1 booking' : count($numbers).' bookings', implode(', ', $numbers)));
        }
    }

    /**
     * Each entry behind these rows gets its counter entry, the newest first, so no balance goes below what it was on the way.
     *
     * @param  list<string>  $sources
     */
    private function reverseEntries(array $sources): void
    {
        $entries = DB::table('journal_entries as e')->whereIn('e.source_id', array_values(array_unique($sources)))->where('e.kind', '<>', EntryKind::Correction->value)
            ->whereNotExists(static fn (Builder $q) => $q->from('journal_entries as r')->whereColumn('r.reverses_entry_id', 'e.id'))->orderByDesc('e.seq')->pluck('e.id');
        foreach ($entries as $id) {
            app(LedgerPoster::class)->reverse((string) $id, 'sample data removed');
        }
    }

    /** @return array<string, int> */
    private static function counts(): array
    {
        return array_combine(self::TABLES, array_map(static fn (string $table): int => DB::table($table)->count(), self::TABLES));
    }
}
