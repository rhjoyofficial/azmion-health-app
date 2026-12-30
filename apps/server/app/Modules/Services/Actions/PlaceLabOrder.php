<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\LabOrder;
use App\Modules\Services\Support\Labs;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\OrderNumber;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Services\Support\ServiceProblem;
use App\Modules\Services\Support\VisitTimes;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Orders tests at a lab (plan-WP-22 decisions 1 and 2): the lines are copied from the price list of now, the price is fixed, and the
 * order waits for its payment. The lab hears nothing of it before that. One transaction, in the order of the plan: person, login, partner, order.
 */
final class PlaceLabOrder
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly OrderAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly BookablePerson $bookable,
        private readonly ConsentStatus $consent,
        private readonly Labs $labs,
        private readonly PartnerBook $partners,
        private readonly VisitTimes $times,
        private readonly OrderNumber $numbers,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws ServiceProblem kind_closed, consent_due, lab_gone, tests_gone, price_changed, window_gone (409)
     * @throws NotFoundHttpException this login does not act for the person
     */
    public function handle(User $user, string $personId, LabOrder $wish): ServiceOrder
    {
        return DB::transaction(function () use ($user, $personId, $wish): ServiceOrder {
            $this->guard->hold($personId);
            $this->access->side($user, $personId);
            $this->signedIn->assert($user->id);
            // The id is made of the login and the page, so nobody finds the order of another login with a page id of theirs.
            $id = $wish->formId === null ? (string) Str::uuid7() : Uuid::uuid5($user->id, $wish->formId)->toString();
            $placed = ServiceOrder::query()->whereKey($id)->where('person_id', $personId)->first();
            if ($placed !== null) {
                return $placed;
            }
            if (! $this->bookable->is($personId)) {
                throw new NotFoundHttpException;
            }
            if (! $this->consent->isCurrentFor($personId)) {
                throw new ServiceProblem('consent_due');
            }
            if (! $this->labs->isOpen($wish->kind)) {
                throw new ServiceProblem('kind_closed');
            }
            // Under the lock of the partner: an end or a pause of the same moment is seen here, and this order is seen by it.
            $this->partners->hold($wish->partnerId);
            $lab = $this->labs->find($wish) ?? throw new ServiceProblem('lab_gone', field: 'partner');
            $tests = $this->tests($wish);
            $total = (int) $tests->sum('price_taka');
            if ($total !== $wish->shownTaka) {
                throw new ServiceProblem('price_changed', field: 'total', facts: ['total_taka' => $total]);
            }
            [$from, $to] = $wish->isHome() ? $this->times->of((string) $wish->day, (string) $wish->window) : [null, null];
            $now = $this->clock->now();

            $order = ServiceOrder::query()->create([
                'id' => $id, 'number' => $this->numbers->next(), 'kind' => $wish->kind, 'person_id' => $personId, 'ordered_by' => $user->id, 'partner_id' => $lab->id,
                'status' => 'requested', 'total_taka' => $total, 'wanted_from' => $from, 'wanted_to' => $to,
                'address_enc' => $wish->isHome() ? $wish->address : null, 'upazila_id' => $wish->isHome() ? $wish->upazilaId : null,
            ]);
            foreach ($tests as $test) {
                ServiceOrderItem::query()->create(['order_id' => $order->id, 'partner_service_id' => $test->id, 'name_snapshot' => $test->name_en, 'quantity' => 1,
                    'unit_price_taka' => $test->price_taka, 'line_total_taka' => $test->price_taka]);
            }
            $order->forceFill(['priced_at' => $now, 'pay_by' => $now->addMinutes($this->settings->int('services.pay_minutes_lab'))])->save();
            ServiceOrderEvent::query()->create(['order_id' => $order->id, 'from_status' => null, 'to_status' => $order->status, 'by_user_id' => $user->id, 'note' => 'placed', 'at' => $now]);
            $this->audit->audit('service_order.placed', $order, after: ['number' => $order->number, 'kind' => $order->kind, 'partner_id' => $order->partner_id, 'total_taka' => $total, 'lines' => $tests->count()]);

            return $order->refresh();
        }, 3);
    }

    /**
     * @return Collection<int, PartnerService>
     *
     * @throws ServiceProblem tests_gone (409): one of them is not on the list of this lab (any more)
     */
    private function tests(LabOrder $wish): Collection
    {
        $tests = PartnerService::query()->where('partner_id', $wish->partnerId)->where('kind', Labs::TEST)->where('is_active', true)->whereKey($wish->serviceIds)->orderBy('id')->get();

        return $tests->count() === count($wish->serviceIds) && $tests->isNotEmpty() ? $tests : throw new ServiceProblem('tests_gone', field: 'tests');
    }
}
