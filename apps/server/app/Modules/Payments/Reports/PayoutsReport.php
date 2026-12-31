<?php

declare(strict_types=1);

namespace App\Modules\Payments\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\Names;
use App\Core\Reports\Report;
use App\Core\Reports\RowPieces;
use App\Core\Reports\Sight;
use App\Core\Reports\Unit;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Support\Facades\DB;

/**
 * What the batches held for the doctors, by the day a batch was made for (plan-WP-24 decision 6). These are the amounts finance agreed to; what
 * the bank really paid, on the day it paid, stands in the money report from the books.
 */
final readonly class PayoutsReport implements Report
{
    public function __construct(private PermissionSet $permissions) {}

    public function key(): string
    {
        return 'payouts';
    }

    public function sight(User $user): ?Sight
    {
        return Sight::of($this->permissions->rolesFor($user), ['FIN', 'ADM'], []);
    }

    public function narrows(Sight $sight): array
    {
        return [];
    }

    public function columns(Sight $sight): array
    {
        return [new Column('batch_day', Unit::Day), new Column('batch_state'), new Column('doctor'), new Column('payout_state'),
            new Column('payouts', Unit::Count, adds: true), new Column('amount', Unit::Taka, adds: true)];
    }

    public function rows(Ask $ask): iterable
    {
        $doctors = Names::doctors();
        $items = DB::table('payout_items as i')->join('payout_runs as b', 'b.id', '=', 'i.payout_run_id')->whereBetween('b.scheduled_for', [$ask->span->from, $ask->span->to])
            ->select(['i.id', 'i.doctor_id', 'i.amount_taka', 'i.status', 'b.status as batch'])->selectRaw('b.scheduled_for::timestamptz AS at, b.scheduled_for::text AS day');
        foreach (RowPieces::of($items) as $row) {
            /** @var object{day: string, batch: string, doctor_id: string, status: string, amount_taka: int} $row */
            yield ['batch_day' => $row->day, 'batch_state' => Words::get("money_office.batch_state.{$row->batch}"), 'doctor' => $doctors[$row->doctor_id] ?? null,
                'payout_state' => Words::get("reports.payout.{$row->status}"), 'payouts' => 1, 'amount' => (int) $row->amount_taka];
        }
    }

    /** From the batches, which hold their own sum, and from the requests of the doctors. */
    public function sums(Ask $ask): array
    {
        $batches = DB::table('payout_runs')->whereBetween('scheduled_for', [$ask->span->from, $ask->span->to]);

        return [
            'payouts' => DB::table('withdrawal_requests as w')->whereIn('w.payout_item_id', DB::table('payout_items')->select('id')->whereIn('payout_run_id', $batches->clone()->select('id')))->count(),
            'amount' => (int) $batches->clone()->sum('total_taka'),
        ];
    }
}
