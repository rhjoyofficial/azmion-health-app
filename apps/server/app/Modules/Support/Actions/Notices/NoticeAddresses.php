<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Notify\Models\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Where a notice leads, made from the type of its thing for the website the reader is on (plan-WP-15 decision 16). The row holds a
 * type and an id only; an address never comes from it. The page behind the address asks for the right again.
 *
 * A package whose notices have a link adds its type here. Null: this website has no page for it.
 */
final class NoticeAddresses
{
    /** type => surface => page. {id} is the thing, {person} the person of the notice, {doctor} the doctor of the offer. */
    private const array PAGES = [
        'booking' => [
            'app' => '/app/people/{person}/bookings/{id}',
            'console' => '/console/bookings/{id}',
            'admin' => '/admin/bookings/{id}',
        ],
        // plan-WP-12 decision 43: a doctor asks the patient to see another doctor.
        'referral' => ['app' => '/app/people/{person}/referrals/{id}'],
        // The page where the doctor writes, signs and ends (WP-17).
        'consult_prescription' => ['console' => '/console/consults/{id}/prescription'],
        // The patient's page; for the doctor the one paper that doctor signed; for the medical lead the page that asks for a reason first.
        'prescription' => ['app' => '/app/prescriptions/{id}', 'console' => '/console/prescriptions/{id}', 'admin' => '/admin/prescriptions/{id}'],
        'report' => ['app' => '/app/reports/{id}', 'console' => '/console/reports/{id}'],
        // plan-WP-21: what a doctor on duty answered.
        'doctor_chat' => ['app' => '/app/doctor-chats/{id}'],
        // plan-WP-16: a call, for whoever may enter it, and the consult that waits for the office.
        'consult' => [
            'app' => '/app/people/{person}/consults/{id}/call',
            'console' => '/console/consults/{id}/call',
            'admin' => '/admin/consults/waiting?consult={id}',
        ],
        // Watching it, or asking for it when its days are over.
        'recording' => ['app' => '/app/people/{person}/consults/{id}/recording'],
        // plan-WP-24: who helps the patient now, and the end of it.
        'assist_session' => ['app' => '/app/people/{person}/assist/{id}'],
        // The code of the SMS is typed there; the page asks whose invitation it is.
        'call_invite' => ['app' => '/app/calls/code'],
        // The line of "a doctor now": to the supervisor of the shift and to the office. {id} is the shift, or the booking of one patient.
        'duty_queue' => ['console' => '/console/duty/queue', 'admin' => '/admin/bookings'],
        'duty_patient' => ['console' => '/console/duty/queue', 'admin' => '/admin/bookings/{id}'],
        'family_member' => ['app' => '/app/family'],
        'caregiver_link' => ['app' => '/app/caregivers'],
        'vault_shares' => [
            'app' => '/app/people/{id}/vault/shares',
            'console' => '/console/shared-records/{id}',
        ],
        // A dangerous value: what no doctor has answered yet, and to the doctors on duty the alert itself.
        'critical_alert' => ['app' => '/app/people/{person}/vault/alerts/{id}', 'console' => '/console/critical-alerts/{id}'],
        // plan-WP-22: a lab took a report back. The values typed from it; for the doctor the list that says which one.
        'withdrawn_report' => ['app' => '/app/people/{person}/vault/values', 'console' => '/console/shared-records'],
        // An order at a lab or a pharmacy: for the patient's side, and for the partner that has it.
        'service_order' => ['app' => '/app/people/{person}/orders/{id}'],
        'partner_order' => ['admin' => '/admin/partner/orders/{id}'],
        // The owner stops it on the page of the security. By its second address, which opens also while a new text waits for a yes: the
        // move does not wait for that.
        'phone_move' => ['app' => '/app/settings/devices', 'admin' => '/admin/phone-moves/{id}'],
        'account_invitation' => ['app' => '/app/invitations'],
        'doctor_document_type' => ['console' => '/console/credentials'],
        'doctor_fee_offer' => [
            'console' => '/console/fee-offers',
            'admin' => '/admin/doctors/{doctor}',
        ],
        'health_video' => [
            'console' => '/console/videos/{id}',
            'admin' => '/admin/videos/{id}',
        ],
        'doctor_application' => ['admin' => '/admin/doctor-applications/{id}'],
        'doctor' => ['admin' => '/admin/doctors/{id}'],
        'staff_login' => ['admin' => '/admin/staff/{id}'],
        // To the payer, and to finance.
        'checkout' => ['app' => '/app/payments/{id}'],
        'payment' => ['admin' => '/admin/money/payments/{id}'],
        'refund_request' => ['admin' => '/admin/money/refunds?request={id}'],
        // What the night found. The first page of finance counts it; the list with this one in it comes with WP-13b.
        'money_difference' => ['admin' => '/admin/money/differences'],
        'support_thread' => [
            'app' => '/app/support',
            'console' => '/console/support',
            'admin' => '/admin/support/threads/{id}',
        ],
        'complaint' => ['app' => '/app/complaints/{id}', 'console' => '/console/complaints/{id}'],
        // For whoever handles it; a supervisor has the login of a doctor.
        'complaint_case' => ['admin' => '/admin/complaints/{id}', 'console' => '/console/shift-complaints/{id}'],
        'complaint_question' => ['console' => '/console/questions/{id}'],
        'consult_review' => ['app' => '/app/consults/{id}/review'],
        'review' => ['admin' => '/admin/reviews'],
        'contact_message' => ['admin' => '/admin/support/contact/{id}'],
        'support_task' => ['admin' => '/admin/support/tasks?filter[task]={id}'],
        // One page for all three: the wallet shows the dues of its owner too, also of somebody they may not see any more.
        'patient_due' => ['app' => '/app/wallet'],
        'wallet_adjustment' => ['app' => '/app/wallet'],
        'wallet_payout' => ['app' => '/app/wallet', 'admin' => '/admin/money/wallet-payouts'],
        // To the doctor whose money it is; the page shows the own earnings only.
        'doctor_earnings' => ['console' => '/console/earnings'],
        'withdrawal_request' => ['admin' => '/admin/money/withdrawals'],
        // The money of the AI for today is spent (WP-20).
        'ai_vendor' => ['admin' => '/admin/ai'],
        // To the admins and the medical lead: what a doctor on duty opened without a yes (WP-19).
        'emergency_access' => ['admin' => '/admin/emergency-access'],
        // To the doctor who signed the paper: the list of the requests that wait for them.
        'correction' => ['console' => '/console/corrections'],
        // To the admins and the medical lead: a severe incident that nobody has yet (WP-24).
        'incident' => ['admin' => '/admin/incidents/{id}'],
        'record_access' => ['app' => '/app/account/access-log?filter[person]={person}'],
    ];

    public static function knows(string $type): bool
    {
        return array_key_exists($type, self::PAGES);
    }

    /**
     * @param  'app'|'console'|'admin'  $surface
     * @param  list<Notification>  $notices  those that can be opened
     * @return array<string, string> id of the notice => the address on this website
     */
    public function of(string $surface, array $notices): array
    {
        $offers = $surface === 'admin' ? array_filter($notices, fn (Notification $one): bool => ($one->data['type'] ?? null) === 'doctor_fee_offer') : [];
        $doctors = $offers === [] ? [] : DB::table('doctor_fee_offers')->whereIn('id', array_map(fn (Notification $one): ?string => $one->data['id'] ?? null, $offers))->pluck('doctor_id', 'id')->all();

        $addresses = [];
        foreach ($notices as $notice) {
            $page = self::PAGES[$notice->data['type'] ?? ''][$surface] ?? null;
            $values = ['{id}' => $notice->data['id'] ?? null, '{person}' => $notice->person_id, '{doctor}' => $doctors[$notice->data['id'] ?? ''] ?? null];
            $address = $page === null ? null : strtr($page, array_filter($values));
            // Something it needs is not there: no address at all.
            if ($address !== null && ! str_contains($address, '{')) {
                $addresses[$notice->id] = $address;
            }
        }

        return $addresses;
    }
}
