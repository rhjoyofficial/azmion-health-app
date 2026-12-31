<?php

declare(strict_types=1);

use App\Core\Sheets\SheetWriter;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Http\Controllers\Admin\ApprovalsController;
use App\Modules\Payments\Http\Controllers\Admin\BankFilesController;
use App\Modules\Payments\Http\Controllers\Admin\BatchesController;
use App\Modules\Payments\Http\Controllers\Admin\DifferencesController;
use App\Modules\Payments\Http\Controllers\Admin\LedgerController;
use App\Modules\Payments\Http\Controllers\Admin\LeftSharesController;
use App\Modules\Payments\Http\Controllers\Admin\MoneyHomeController;
use App\Modules\Payments\Http\Controllers\Admin\PapersController;
use App\Modules\Payments\Http\Controllers\Admin\PaymentsController;
use App\Modules\Payments\Http\Controllers\Admin\RefundRequestsController;
use App\Modules\Payments\Http\Controllers\Admin\RefundsController;
use App\Modules\Payments\Http\Controllers\Admin\WithdrawalsController;
use App\Modules\Payments\Support\MoneyRights;
use Illuminate\Support\Facades\Route;

// WP-13a, finance (plan-WP-13, "Routes"). Every write that moves money asks for a fresh proof of who is there (`step_up`).
Route::prefix('admin/money')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page'])
    ->name('admin.money.')->whereUuid(['payment', 'refund', 'checkout', 'request', 'invoice', 'approval', 'withdrawal', 'run', 'item', 'doctor', 'earning', 'difference'])->group(function (): void {
        $read = 'can:payments.ledger.read';
        $issue = 'can:payments.refunds.issue';
        $held = ['can:payments.held_payments.decide', 'step_up', 'throttle:api'];

        Route::get('/', [MoneyHomeController::class, 'index'])->middleware([$read, 'throttle:api'])->name('home');
        Route::get('payments', [PaymentsController::class, 'index'])->middleware([$read, 'throttle:api'])->name('payments.index');
        Route::get('payments/{payment}', [PaymentsController::class, 'show'])->middleware([$read, 'throttle:api'])->name('payments.show');
        Route::post('payments/{payment}/release', [PaymentsController::class, 'release'])->middleware($held)->defaults('surface', 'admin')->name('payments.release');
        Route::post('payments/{payment}/refuse', [PaymentsController::class, 'refuse'])->middleware($held)->defaults('surface', 'admin')->name('payments.refuse');

        Route::get('refunds', [RefundsController::class, 'index'])->middleware([$issue, 'throttle:api'])->name('refunds.index');
        Route::middleware([$issue, 'step_up', 'throttle:api'])->group(function (): void {
            Route::post('refunds', [RefundsController::class, 'store'])->defaults('surface', 'admin')->name('refunds.store');
            foreach (['approve' => 'approve', 'refuse' => 'refuse', 'again' => 'again', 'to-wallet' => 'toWallet', 'panel' => 'panel'] as $path => $method) {
                Route::post("refunds/{refund}/{$path}", [RefundsController::class, $method])->defaults('surface', 'admin')->name("refunds.{$path}");
            }
            Route::post('left-shares/{earning}', [LeftSharesController::class, 'ask'])->defaults('surface', 'admin')->name('left-shares.ask');
            Route::post('refund-requests/{request}/answer', [RefundRequestsController::class, 'answer'])->defaults('surface', 'admin')->name('refund-requests.answer');
        });
        // Support writes down what a patient asks for; no money moves by it.
        Route::post('checkouts/{checkout}/refund-request', [RefundRequestsController::class, 'store'])->middleware(['can:payments.refunds.request', 'throttle:api'])->name('checkouts.refund-request');

        Route::get('papers', [PapersController::class, 'index'])->middleware([$read, 'throttle:api'])->name('papers.index');
        Route::get('papers/{invoice}', [PapersController::class, 'show'])->middleware(['signed', $read, 'throttle:api'])->name('papers.show');

        // WP-13c: the money of doctors. Each step has its own right: one agrees, one makes the batch, another one approves it.
        $decides = 'can:payments.withdrawals.decide';
        Route::get('withdrawals', [WithdrawalsController::class, 'index'])->middleware(['can_any:payments.withdrawals.decide,payments.payout_holds.lift', 'throttle:api'])->name('withdrawals.index');
        Route::post('withdrawals/{withdrawal}/decide', [WithdrawalsController::class, 'decide'])->middleware([$decides, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('withdrawals.decide');
        // A doctor who has left cannot ask any more: one person of finance starts the last payout, a second one agrees.
        Route::post('last-payouts/{doctor}', [WithdrawalsController::class, 'last'])->middleware([$decides, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('last-payouts.ask');
        Route::post('left-doctors/{doctor}/account', [WithdrawalsController::class, 'account'])->middleware([$decides, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('left-doctors.account');
        Route::middleware(['can:payments.payout_holds.lift', 'step_up', 'throttle:api'])->group(function (): void {
            Route::post('payout-holds/{doctor}', [WithdrawalsController::class, 'stop'])->defaults('surface', 'admin')->name('payout-holds.open');
            Route::post('payout-holds/{doctor}/lift', [WithdrawalsController::class, 'lift'])->defaults('surface', 'admin')->name('payout-holds.lift');
        });
        Route::middleware(['can_any:payments.payout_runs.create,payments.payout_runs.approve', 'throttle:api'])->group(function (): void {
            Route::get('batches', [BatchesController::class, 'index'])->name('batches.index');
            Route::get('batches/{run}', [BatchesController::class, 'show'])->name('batches.show');
        });
        Route::post('batches', [BatchesController::class, 'store'])->middleware(['can:payments.payout_runs.create', 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('batches.store');
        Route::post('batches/{run}/approve', [BatchesController::class, 'approve'])->middleware(['can:payments.payout_runs.approve', 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('batches.approve');
        Route::post('batches/{run}/cancel', [BatchesController::class, 'cancel'])->middleware(['can_any:payments.payout_runs.create,payments.payout_runs.approve', 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('batches.cancel');
        Route::middleware(['can:payments.payout_items.mark_paid', 'step_up', 'throttle:api'])->group(function (): void {
            foreach (['paid', 'failed', 'returned'] as $way) {
                Route::post("batches/{run}/items/{item}/{$way}", [BatchesController::class, $way])->defaults('surface', 'admin')->name("batches.items.{$way}");
            }
        });
        // The whole account number, one line at a time: the PIN, the limit for whoever looks up people, and an audit line for each.
        Route::post('batches/{run}/items/{item}/account', [BatchesController::class, 'account'])->middleware(['can:payments.payout_items.mark_paid', 'can:doctors.bank_details.read', 'step_up', 'throttle:patient_lookup'])
            ->defaults('surface', 'admin')->name('batches.items.account');
        // plan-WP-24 decision 14: all open lines of a batch as a file for the bank.
        Route::post('batches/{run}/bank-list/{format}', [BatchesController::class, 'bankList'])->whereIn('format', array_keys(SheetWriter::MIME))
            ->middleware(['can:payments.payout_items.mark_paid', 'can:doctors.bank_details.read', 'step_up', 'throttle:exports'])->defaults('surface', 'admin')->name('batches.bank-list');
        // WP-13c: the files of the bank, what does not agree, and the books. Only an answer to a difference asks for the PIN.
        $compares = 'can:payments.reconciliation.run';
        Route::get('bank-files', [BankFilesController::class, 'index'])->middleware([$compares, 'throttle:api'])->name('bank-files.index');
        Route::post('bank-files', [BankFilesController::class, 'store'])->middleware([$compares, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('bank-files.store');
        Route::get('differences', [DifferencesController::class, 'index'])->middleware([$compares, 'throttle:api'])->name('differences.index');
        Route::post('differences/{difference}/solve', [DifferencesController::class, 'solve'])->middleware([$compares, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('differences.solve');
        Route::get('ledger', [LedgerController::class, 'index'])->middleware([$read, 'throttle:api'])->name('ledger.index');
        // Each kind of request has its own right: the route asks for one of them, TwoPeople for the one of the row.
        Route::middleware(['can_any:'.implode(',', MoneyRights::agreeing()), 'step_up', 'throttle:api'])->group(function (): void {
            Route::post('approvals/{approval}/approve', [ApprovalsController::class, 'approve'])->defaults('surface', 'admin')->name('approvals.approve');
            Route::post('approvals/{approval}/refuse', [ApprovalsController::class, 'refuse'])->defaults('surface', 'admin')->name('approvals.refuse');
        });
        // The new account of a doctor who has left, one at a time: the PIN, the limit for whoever looks up people, and an audit line for each.
        Route::post('approvals/{approval}/account', [ApprovalsController::class, 'account'])->middleware(['can:'.LeftAccount::READS, 'can_any:'.implode(',', LeftAccount::KEYS), 'step_up', 'throttle:patient_lookup'])
            ->defaults('surface', 'admin')->name('approvals.account');
    });
