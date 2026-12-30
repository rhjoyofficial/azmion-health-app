<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Actions\Payouts\LiftPayoutHold;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\LastPayout;
use App\Modules\Payments\Http\Requests\DecideWithdrawalRequest;
use App\Modules\Payments\Http\Requests\LeftAccountRequest;
use App\Modules\Payments\Http\Requests\MakeBatchRequest;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use App\Modules\Payments\Http\Support\PayoutPages;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** The requests of doctors for their money, what goes into the next batch, and the doctors whose payouts are stopped. */
final class WithdrawalsController
{
    private const int HOLDS = 50;

    public function index(Request $request, PayoutPages $pages, Clock $clock): Response
    {
        $viewer = MoneyToast::staff($request);
        $asked = ListQuery::from($request)->defaultSort('id')->cursor(WithdrawalRequest::query()->where('status', 'requested'));
        $approved = WithdrawalRequest::query()->where('status', 'approved')->orderBy('created_at')->orderBy('id')->limit(MakeBatchRequest::MOST + 1)->get();
        $holds = PayoutHold::query()->whereNull('lifted_at')->orderBy('opened_at')->orderBy('id')->limit(self::HOLDS + 1)->get();
        $asks = MoneyApproval::query()->whereIn('kind', [LiftPayoutHold::KIND, LastPayout::KIND, LeftAccount::KIND])->where('status', 'pending')->where('expires_at', '>', $clock->now())->get(['kind', 'subject_id']);
        $askedFor = static fn (string $kind): array => array_values(array_map(strval(...), $asks->where('kind', $kind)->pluck('subject_id')->all()));

        return Inertia::render('admin/money/withdrawals', [
            'requests' => ['data' => $pages->requests($viewer, $asked->data), 'meta' => $asked->meta],
            'approved' => ['rows' => $pages->requests($viewer, $approved->take(MakeBatchRequest::MOST)), 'hasMore' => $approved->count() > MakeBatchRequest::MOST],
            'holds' => ['rows' => $pages->holds($viewer, $holds->take(self::HOLDS), $askedFor(LiftPayoutHold::KIND)), 'hasMore' => $holds->count() > self::HOLDS],
            'left' => $pages->left($viewer, $askedFor(LastPayout::KIND), $askedFor(LeftAccount::KIND)),
            'today' => DhakaTime::date($clock->now()),
            'batchUrl' => Gate::forUser($viewer)->allows('payments.payout_runs.create') ? MoneyAddress::BATCHES : null,
        ]);
    }

    public function decide(DecideWithdrawalRequest $request, string $withdrawal, DecideWithdrawal $decide): RedirectResponse
    {
        $by = MoneyToast::staff($request);
        if (! $request->agrees()) {
            $decide->reject($by, strtolower($withdrawal), $request->note());

            return self::back('withdrawal_refused');
        }

        return self::back($decide->approve($by, strtolower($withdrawal)) ? 'withdrawal_agreed' : 'withdrawal_not_covered');
    }

    public function stop(MoneyNoteRequest $request, string $doctor, StopPayouts $stop): RedirectResponse
    {
        $stop->byHand(MoneyToast::staff($request), strtolower($doctor), $request->note());

        return self::back('payouts_stopped');
    }

    public function lift(MoneyNoteRequest $request, string $doctor, LiftPayoutHold $lift): RedirectResponse
    {
        $lift->ask(MoneyToast::staff($request), strtolower($doctor), $request->note());

        return self::back('waits');
    }

    public function last(MoneyNoteRequest $request, string $doctor, LastPayout $last): RedirectResponse
    {
        $last->ask(MoneyToast::staff($request), strtolower($doctor), $request->note());

        return self::back('waits');
    }

    public function account(LeftAccountRequest $request, string $doctor, LeftAccount $account): RedirectResponse
    {
        $account->ask(MoneyToast::staff($request), strtolower($doctor), $request->account(), $request->note());

        return self::back('waits');
    }

    private static function back(string $what): RedirectResponse
    {
        return MoneyToast::back($what, MoneyAddress::WITHDRAWALS);
    }
}
