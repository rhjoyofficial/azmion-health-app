<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Audit\AuditContext;
use App\Core\Sample\SampleTally;
use App\Models\User;
use App\Modules\Payments\Actions\Refunds\SettleSaleDebts;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use App\Modules\Services\Actions\PlaceLabOrder;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\LabOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orders of the sample patient at the sample lab that the PU login works for (plan-WP-22, sample data): one that waits for an answer, one
 * the lab has said yes to, one that is done, and one the patient left with the money back. Made by the Actions and the practice bank, so
 * the pages, the money and what we owe the lab are what they would be in life. Medicines wait for sample prescriptions.
 *
 * A reset takes every order of a sample PERSON, also those made on the pages since. The money behind it goes with MoneySample, which comes after.
 */
final class ServiceSample extends SamplePart
{
    private const array TABLES = ['service_orders', 'service_order_items', 'service_order_events', 'checkouts', 'payments', 'payment_events', 'refunds'];

    protected function write(SampleTally $tally): void
    {
        [$patient, $desk] = array_map(static fn (string $code): User => User::query()->where('email', LoginsSample::email($code))->where('is_sample', true)->first()
            ?? throw new RuntimeException('ServiceSample needs the sample logins: LoginsSample must run first.'), ['PAT', 'PU']);
        $person = (string) DB::table('persons')->where('user_id', $patient->id)->value('id');
        $till = app(PracticeTill::class);
        if (! $till->isOpen() || DB::table('service_orders')->where('person_id', $person)->exists()) {
            return;
        }
        $before = self::counts();
        $lab = (string) DB::table('partners')->where('name', PartnerSample::PU_LAB)->where('is_sample', true)->value('id');
        $tests = DB::table('partner_services')->where('partner_id', $lab)->where('kind', 'lab_test')->orderBy('code')->pluck('price_taka', 'id')->all();
        app(AuditContext::class)->setActingForPersonId(null);
        [, $accepted, $done, $left] = array_map(static function (int $place) use ($patient, $person, $lab, $tests, $till): ServiceOrder {
            $of = array_slice($tests, $place % count($tests), 1, true);
            $order = app(PlaceLabOrder::class)->handle($patient, $person, new LabOrder(LabOrder::WALK_IN, $lab, array_map(strval(...), array_keys($of)), (int) array_sum($of)));
            $till->payOrder($patient, $order);

            return $order;
        }, range(0, 3));

        app(AnswerOrder::class)->accept($desk, $accepted->id);
        app(AnswerOrder::class)->accept($desk, $done->id);
        app(WorkOnOrder::class)->sampleTaken($desk, $done->id);
        app(WorkOnOrder::class)->complete($desk, $done->id);
        app(CancelOrder::class)->handle($patient, $left->id);
        // What the job of the ended orders does: now, so that the pages show it without a running queue.
        app(SettleSaleDebts::class)->handle($left->id);

        foreach (self::counts() as $table => $count) {
            if ($count > $before[$table]) {
                $tally->add($table, $count - $before[$table]);
            }
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $people = DB::table('persons')->select('id')->where('is_sample', true);
        $real = DB::table('service_orders as o')->join('partners as p', 'p.id', '=', 'o.partner_id')->where('p.is_sample', true)->whereNotIn('o.person_id', clone $people)->count();
        if ($real > 0) {
            throw new RuntimeException(sprintf('Nothing was removed: %d %s of people who are not sample data %s at a sample partner, and a reset never touches those people. '
                .'On a local machine, start with an empty database instead (migrate:fresh, db:seed, sample:seed).', $real, $real === 1 ? 'order' : 'orders', $real === 1 ? 'is' : 'are'));
        }
        $orders = DB::table('service_orders')->whereIn('person_id', $people)->pluck('id')->all();
        // The doors of the guards ask the order, so its children go first (2026_12_31_022015).
        $this->delete($tally, 'prescription_shares', static fn (Builder $q) => $q->whereIn('service_order_id', $orders));
        $this->delete($tally, 'service_order_events', static fn (Builder $q) => $q->whereIn('order_id', $orders));
        $this->delete($tally, 'service_order_items', static fn (Builder $q) => $q->whereIn('order_id', $orders));
        $this->delete($tally, 'service_orders', static fn (Builder $q) => $q->whereIn('id', $orders));
    }

    /** @return array<string, int> */
    private static function counts(): array
    {
        return array_combine(self::TABLES, array_map(static fn (string $table): int => DB::table($table)->count(), self::TABLES));
    }
}
