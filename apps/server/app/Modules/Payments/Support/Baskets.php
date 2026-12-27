<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Takes the money rows in the order of plan-WP-13 ("Lock order", rows 9 to 12), each kind by id. A basket is written without a change,
 * not only locked: at REPEATABLE READ a locked row does not stop the later one (repo CLAUDE.md).
 */
final class Baskets
{
    /**
     * @param  array<int, string>  $and  other baskets that are needed too: all are taken in one order
     * @return Collection<string, Checkout> every basket of one thing, by id: the living one, and those that ended
     */
    public function lockFor(string $purposeType, string $purposeId, array $and = []): Collection
    {
        return $this->lock([...Checkout::query()->where('purpose_type', $purposeType)->where('purpose_id', $purposeId)->pluck('id')->all(), ...$and]);
    }

    /**
     * @param  array<int, string>  $ids
     * @return Collection<string, Checkout> by id
     */
    public function lock(array $ids): Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            Checkout::query()->whereKey($id)->toBase()->update(['updated_at' => DB::raw('updated_at')]);
        }

        return Checkout::query()->whereKey($ids)->orderBy('id')->get()->keyBy('id');
    }

    /**
     * The dues that these baskets ask for, whether a basket holds them now or let them go.
     *
     * @param  array<int, string>  $checkoutIds
     * @return Collection<string, PatientDue> by id
     */
    public function lockDuesIn(array $checkoutIds): Collection
    {
        return PatientDue::query()->whereIn('id', fn ($line) => $line->select('patient_due_id')->from('checkout_lines')->whereIn('checkout_id', $checkoutIds)->whereNotNull('patient_due_id'))
            ->orWhereIn('in_checkout_id', $checkoutIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * @param  array<int, string>  $checkoutIds
     * @return Collection<string, Payment> by id
     */
    public function lockPayments(array $checkoutIds): Collection
    {
        return Payment::query()->whereIn('checkout_id', $checkoutIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * @param  array<int, string>  $checkoutIds
     * @return Collection<string, Refund> by id
     */
    public function lockRefunds(array $checkoutIds): Collection
    {
        return Refund::query()->whereIn('checkout_id', $checkoutIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }
}
