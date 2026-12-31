<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GivePharmacyConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Prescriptions\Support\PharmacyLine;
use App\Modules\Prescriptions\Support\PharmacyPaper;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\OrderNotices;
use App\Modules\Services\Support\OrderNumber;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Services\Support\Pharmacies;
use App\Modules\Services\Support\PharmacyOrder;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sends medicines of a signed prescription to a pharmacy (plan-WP-22 decisions 3 to 5), with the yes of the patient's side as a row of
 * evidence for exactly this order. The pharmacy sees it at once, because it has to name the price. The lines are the medicines that were
 * chosen and no other. One transaction: person, login, prescription, partner, order.
 */
final class SendToPharmacy
{
    public function __construct(
        private readonly PharmacyPapers $papers,
        private readonly PersonGuard $guard,
        private readonly OrderAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly BookablePerson $bookable,
        private readonly ConsentStatus $terms,
        private readonly GivePharmacyConsent $consent,
        private readonly Pharmacies $pharmacies,
        private readonly PartnerBook $partners,
        private readonly OrderMoves $moves,
        private readonly OrderNotices $notices,
        private readonly OrderNumber $numbers,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws ServiceProblem kind_closed, consent_due, paper_changed, already_sent, too_many_open, pharmacy_gone (409)
     * @throws NotFoundHttpException this login does not send papers of this person
     */
    public function handle(User $user, string $prescriptionId, PharmacyOrder $wish): ServiceOrder
    {
        $personId = $this->papers->toSend($user, $prescriptionId)[0]->personId;

        return DB::transaction(function () use ($user, $prescriptionId, $personId, $wish): ServiceOrder {
            $this->guard->hold($personId);
            $this->access->side($user, $personId, isMedicine: true);
            $this->signedIn->assert($user->id);
            // As for a lab: the id is made of the login and the page.
            $id = $wish->formId === null ? (string) Str::uuid7() : Uuid::uuid5($user->id, $wish->formId)->toString();
            $placed = ServiceOrder::query()->whereKey($id)->where('person_id', $personId)->first();
            if ($placed !== null) {
                return $placed;
            }
            if (! $this->bookable->is($personId)) {
                throw new NotFoundHttpException;
            }
            if (! $this->terms->isCurrentFor($personId)) {
                throw new ServiceProblem('consent_due');
            }
            if (! $this->pharmacies->isOpen($wish->shownLocale)) {
                throw new ServiceProblem('kind_closed');
            }
            // Read again behind its lock: the doctor may have signed a change since the page was opened.
            $this->papers->hold($prescriptionId);
            [$paper] = $this->papers->toSend($user, $prescriptionId);
            $lines = $this->lines($paper, $wish);
            $this->assertRoom($paper);
            $this->partners->hold($wish->partnerId);
            $pharmacy = $this->pharmacies->find($wish->partnerId, $wish->upazilaId) ?? throw new ServiceProblem('pharmacy_gone', field: 'partner_id');
            $now = $this->clock->now();
            $consentId = $this->consent->give($user, $personId, $id, $wish->textVersion, $wish->shownLocale);

            $order = ServiceOrder::query()->create([
                'id' => $id, 'number' => $this->numbers->next(), 'kind' => OrderAccess::MEDICINE, 'person_id' => $personId, 'ordered_by' => $user->id, 'partner_id' => $pharmacy->id,
                'prescription_version_id' => $paper->versionId, 'consent_record_id' => $consentId, 'status' => 'requested', 'total_taka' => 0,
                'address_enc' => $wish->address, 'upazila_id' => $wish->upazilaId,
            ]);
            foreach ($lines as $line) {
                ServiceOrderItem::query()->create(['order_id' => $order->id, 'prescription_item_id' => $line->itemId, 'medicine_id' => $line->medicineId, 'name_snapshot' => $line->name,
                    'quantity' => 1, 'unit_price_taka' => 0, 'line_total_taka' => 0]);
            }
            ServiceOrderEvent::query()->create(['order_id' => $order->id, 'from_status' => null, 'to_status' => $order->status, 'by_user_id' => $user->id, 'note' => 'placed', 'at' => $now]);
            $this->audit->audit('service_order.placed', $order, after: ['number' => $order->number, 'kind' => $order->kind, 'partner_id' => $order->partner_id, 'lines' => count($lines)]);
            $this->moves->change($order, 'sent', ['sent_at' => $now], 'sent_to_pharmacy', $user->id);
            $this->papers->shared($paper->versionId, $pharmacy->id, $consentId, $order->id, $user, $now);
            $this->notices->partner($order, OrderNotices::CAME_IN);

            return $order->refresh();
        }, 3);
    }

    /**
     * @return non-empty-list<PharmacyLine>
     *
     * @throws ServiceProblem paper_changed (409): it does not count any more, or it is not the one the page showed
     */
    private function lines(PharmacyPaper $paper, PharmacyOrder $wish): array
    {
        $lines = array_values(array_filter($paper->lines, static fn (PharmacyLine $line): bool => in_array($line->itemId, $wish->itemIds, true)));
        if (! $paper->isValid || $paper->versionId !== $wish->versionId || $lines === [] || count($lines) !== count($wish->itemIds)) {
            throw new ServiceProblem('paper_changed');
        }

        return $lines;
    }

    /** @throws ServiceProblem already_sent, too_many_open (409) */
    private function assertRoom(PharmacyPaper $paper): void
    {
        if ($this->pharmacies->living($paper->versionId) !== null) {
            throw new ServiceProblem('already_sent');
        }
        $most = $this->settings->int('services.medicine_orders_open_max');
        if (ServiceOrder::query()->where('person_id', $paper->personId)->where('kind', OrderAccess::MEDICINE)->whereIn('status', SetPartnerStatus::OPEN)->count() >= $most) {
            throw new ServiceProblem('too_many_open', facts: ['most' => $most]);
        }
    }
}
