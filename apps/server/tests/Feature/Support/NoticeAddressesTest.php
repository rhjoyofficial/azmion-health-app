<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Accounts\Support\SeenPeople;
use App\Modules\Support\Actions\Notices\NoticeAddresses;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/* Where a notice leads: made on the server from the type of its thing, for the website of the reader (plan-WP-15 decision 16). */

const NOTICE_THING = '0194d2a0-0000-7000-8000-000000000001';

const NOTICE_PERSON = '0194d2a0-0000-7000-8000-000000000002';

function wp15b_leadsTo(string $surface, string $type): ?string
{
    $notice = new Notification;
    $notice->forceFill(['id' => '0194d2a0-0000-7000-8000-000000000003', 'person_id' => NOTICE_PERSON, 'data' => ['type' => $type, 'id' => NOTICE_THING]]);

    return app(NoticeAddresses::class)->of($surface, [$notice])[$notice->id] ?? null;
}

it('leads to a page that exists, on the website of the reader', function (string $surface, string $type, ?string $address): void {
    expect(wp15b_leadsTo($surface, $type))->toBe($address);
    if ($address !== null) {
        expect(Route::getRoutes()->match(request()->create($address))->gatherMiddleware())->toContain("surface:{$surface}");
    }
})->with([
    ['app', 'booking', '/app/people/'.NOTICE_PERSON.'/bookings/'.NOTICE_THING],
    ['console', 'booking', '/console/bookings/'.NOTICE_THING],
    ['admin', 'booking', '/admin/bookings/'.NOTICE_THING],
    ['console', 'consult_prescription', '/console/consults/'.NOTICE_THING.'/prescription'],
    ['app', 'consult_prescription', null],
    // The medical lead, who writes a reason there before anything can be read.
    ['admin', 'prescription', '/admin/prescriptions/'.NOTICE_THING],
    // plan-WP-16: the code of an invitation is typed on one page for everybody; the notice names no call.
    ['app', 'call_invite', '/app/calls/code'],
    ['admin', 'consult', '/admin/consults/waiting?consult='.NOTICE_THING],
    ['console', 'call_invite', null],
    ['app', 'referral', '/app/people/'.NOTICE_PERSON.'/referrals/'.NOTICE_THING],
    ['console', 'referral', null],
    // plan-WP-21: the answer of a doctor on duty, for the side of the person alone.
    ['app', 'doctor_chat', '/app/doctor-chats/'.NOTICE_THING],
    ['console', 'doctor_chat', null],
    ['app', 'family_member', '/app/family'],
    ['app', 'caregiver_link', '/app/caregivers'],
    ['app', 'vault_shares', '/app/people/'.NOTICE_THING.'/vault/shares'],
    ['console', 'vault_shares', '/console/shared-records/'.NOTICE_THING],
    // plan-WP-18: no doctor has answered; and to the doctors on duty the alert.
    ['app', 'critical_alert', '/app/people/'.NOTICE_PERSON.'/vault/alerts/'.NOTICE_THING],
    ['console', 'critical_alert', '/console/critical-alerts/'.NOTICE_THING],
    ['admin', 'critical_alert', null],
    // plan-WP-22: a lab took a report back; the values that were typed from it, and the line of the doctor who had read it.
    ['app', 'withdrawn_report', '/app/people/'.NOTICE_PERSON.'/vault/values'],
    ['console', 'withdrawn_report', '/console/shared-records'],
    ['admin', 'withdrawn_report', null],
    ['app', 'service_order', '/app/people/'.NOTICE_PERSON.'/orders/'.NOTICE_THING],
    ['admin', 'service_order', null],
    ['admin', 'partner_order', '/admin/partner/orders/'.NOTICE_THING],
    ['app', 'partner_order', null],
    ['admin', 'phone_move', '/admin/phone-moves/'.NOTICE_THING],
    ['console', 'doctor_document_type', '/console/credentials'],
    ['console', 'doctor_fee_offer', '/console/fee-offers'],
    ['console', 'health_video', '/console/videos/'.NOTICE_THING],
    ['admin', 'health_video', '/admin/videos/'.NOTICE_THING],
    ['admin', 'doctor_application', '/admin/doctor-applications/'.NOTICE_THING],
    ['admin', 'doctor', '/admin/doctors/'.NOTICE_THING],
    // plan-WP-15, 15c.
    ['app', 'consult_review', '/app/consults/'.NOTICE_THING.'/review'],
    ['console', 'consult_review', null],
    ['admin', 'review', '/admin/reviews'],
    // plan-WP-19 decision 23.
    ['admin', 'emergency_access', '/admin/emergency-access'],
    ['console', 'emergency_access', null],
    ['app', 'record_access', '/app/account/access-log?filter[person]='.NOTICE_PERSON],
    ['admin', 'record_access', null],
    // The page of the security, by its address that asks for no consent first: a move must be stopped at once (WP-26, finding 62).
    ['app', 'phone_move', '/app/settings/devices'],
    ['console', 'phone_move', null],
    ['app', 'account_invitation', '/app/invitations'],
    ['admin', 'account_invitation', null],
    // No page for it on this website, or the offer is gone.
    ['admin', 'doctor_fee_offer', null],
    // The money: the payer comes to what was paid, finance to the payment or to the request. Sums still to pay stand in the wallet.
    ['app', 'checkout', '/app/payments/'.NOTICE_THING],
    ['admin', 'checkout', null],
    ['admin', 'payment', '/admin/money/payments/'.NOTICE_THING],
    ['app', 'payment', null],
    ['admin', 'refund_request', '/admin/money/refunds?request='.NOTICE_THING],
    ['app', 'refund_request', null],
    ['admin', 'money_difference', '/admin/money/differences'],
    ['app', 'money_difference', null],
    ['app', 'patient_due', '/app/wallet'],
    ['app', 'wallet_adjustment', '/app/wallet'],
    ['app', 'wallet_payout', '/app/wallet'],
    ['admin', 'wallet_payout', '/admin/money/wallet-payouts'],
    ['admin', 'patient_due', null],
    ['app', 'something_new', null],
]);

it('knows every type a sender puts into a notice', function (): void {
    $types = [];
    foreach (File::allFiles(app_path('Modules')) as $file) {
        preg_match_all('/new NotificationLink\(\s*([^,]+),/', $file->getContents(), $found);
        foreach ($found[1] as $type) {
            if (preg_match("/^'([a-z_]+)'$/", $type, $word) === 1) {
                $types[] = $word[1];
            } elseif ($type === 'self::LINK' && preg_match("/const string LINK = '([a-z_]+)'/", $file->getContents(), $word) === 1) {
                $types[] = $word[1];
            } else {
                // OperationsNotices and MoneyNotices name it in a parameter.
                expect($type)->toBeIn(['$what', '$type']);
                preg_match_all("/string \\\$(?:what|type) = '([a-z_]+)'/", $file->getContents(), $words);
                $types = [...$types, ...$words[1], 'wallet_adjustment', 'patient_due'];
            }
        }
    }

    expect(array_unique($types))->not->toBeEmpty()
        ->and(array_values(array_filter(array_unique($types), fn (string $type): bool => ! NoticeAddresses::knows($type))))->toBe([]);
});

it('names only real keys as news of the family', function (): void {
    $this->seed(NotificationTemplateSeeder::class);

    expect(DB::table('notification_templates')->whereIn('key', SeenPeople::FAMILY_NEWS)->distinct()->count('key'))->toBe(count(SeenPeople::FAMILY_NEWS));
});
