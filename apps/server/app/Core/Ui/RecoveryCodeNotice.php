<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as ViewResponse;
use Inertia\Inertia;
use Inertia\ProvidesInertiaProperties;
use Inertia\RenderContext;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "set up your authenticator again" notice of a recovery-code sign-in (plan-WP-07 decision 14, B-V4, verifier
 * round 2 N8). The second step leaves the codes left in the session. They wait there until a page that DRAWS the
 * banner has been served, and are gone after it: shown once, never spent unseen.
 *
 * Two halves:
 * - the shared prop `notices.recoveryCodeUsed` carries the number only on the pages of PAGES, and only reads it;
 * - the Inertia middleware hands spendWhenShown() the answer that really goes out, and only a 2xx Inertia page of
 *   PAGES that carries the number removes it. A redirect, an error page, a JSON answer, a page of another surface, a
 *   partial reload that does not ask for `notices` (a poll) and a page thrown away for a reload (409, stale assets)
 *   leave it waiting.
 */
final class RecoveryCodeNotice implements ProvidesInertiaProperties
{
    /**
     * The pages that draw the banner: the ones framed by AuthWorkArea (kit/auth/session-timeout-dialog.tsx), which
     * mounts <RecoveryCodeBanner>. RecoveryCodeNoticeKeptTest reads the JS source and fails when this list and the
     * pages that mount the banner differ.
     *
     * @var list<string>
     */
    public const array PAGES = [
        // The pages framed by the AdminPage frame of WP-09 (kit/layouts/admin-page.tsx), which mounts the banner too.
        'admin/accounts/lookup',
        'admin/accounts/phone-move',
        'admin/accounts/phone-moves',
        'admin/ai/changes',
        'admin/ai/consult',
        'admin/ai/index',
        'admin/areas/index',
        'admin/audit/index',
        'admin/audit/recordings',
        'admin/bookings/cannot-come',
        'admin/bookings/index',
        'admin/bookings/show',
        'admin/brand/history',
        'admin/brand/index',
        'admin/cms/edit',
        'admin/cms/index',
        'admin/cms/topics',
        // WP-15b: complaints.
        'admin/complaints/list',
        'admin/complaints/one',
        'admin/reports/files',
        'admin/reports/show',
        'admin/reviews/list',
        'admin/reviews/notes',
        'admin/consent-log',
        'admin/consent-texts/edit',
        'admin/consent-texts/index',
        'admin/consults/index',
        'admin/consults/show',
        'admin/consults/waiting',
        'admin/data-rights/index',
        'admin/data-rights/show',
        'admin/deletions/index',
        'admin/doctor-applications/index',
        'admin/doctor-applications/show',
        'admin/doctor-document-types/index',
        'admin/contents/index',
        'admin/doctors/index',
        'admin/doctors/performance',
        'admin/doctors/show',
        'admin/system/index',
        'admin/fraud/index',
        'admin/fraud/show',
        'admin/history',
        'admin/home',
        'admin/hw/book-doctors',
        'admin/hw/book-start',
        'admin/hw/book-times',
        'admin/hw/booking',
        'admin/hw/call',
        'admin/hw/emergency',
        'admin/hw/index',
        'admin/hw/session',
        'admin/hw/wait',
        'admin/incidents/list',
        'admin/incidents/new',
        'admin/incidents/one',
        'admin/legal-holds',
        'admin/message-log/index',
        'admin/message-texts/index',
        'admin/message-texts/show',
        'admin/money/bank-files',
        'admin/money/batch',
        'admin/money/batches',
        'admin/money/dues',
        'admin/money/differences',
        'admin/money/index',
        'admin/money/ledger',
        'admin/money/papers',
        'admin/money/payment',
        'admin/money/payments',
        'admin/money/refunds',
        'admin/money/wallet-payouts',
        'admin/money/withdrawals',
        'admin/perks/coupons',
        'admin/perks/earn-rules',
        'admin/perks/steps',
        'admin/perks/tokens',
        'admin/prescriptions/show',
        'admin/emergency-access',
        'admin/quality-reviews/index',
        'admin/quality-reviews/show',
        'admin/recording-requests',
        'admin/recording-rules',
        'admin/roles/index',
        'admin/roles/show',
        'admin/roster/index',
        'admin/rule-data/diff',
        'admin/rule-data/index',
        'admin/rule-data/show',
        'admin/settings/history',
        'admin/settings/index',
        'admin/settings/security',
        'admin/settings/show',
        'admin/specialities/index',
        'admin/staff/approvals',
        'admin/staff/index',
        'admin/staff/show',
        // WP-15b: the support desk.
        'admin/support/alarm-phones',
        'admin/support/contact',
        'admin/support/contact-message',
        'admin/support/index',
        'admin/support/tasks',
        'admin/support/thread',
        'admin/videos/index',
        'admin/videos/reports',
        'admin/videos/review',
        'admin/videos/show',
        'admin/videos/topics',
        'admin/partner/index',
        'admin/partner/report',
        'admin/partner/show',
        'admin/partners/index',
        'admin/partners/show',
        'admin/service-orders/index',
        'admin/service-orders/owed',
        'admin/service-orders/show',
        'console/application/form',
        'console/application/status',
        'console/bookings/cannot-come',
        'console/bookings/index',
        'console/bookings/show',
        'console/calls/call',
        'console/chats/index',
        'console/chats/show',
        'console/consent/doctor',
        'console/consults/own-paper',
        'console/consults/prescription',
        'console/credentials/index',
        'console/critical-alerts/index',
        'console/critical-alerts/show',
        'console/corrections/index',
        'console/duty/board',
        'console/duty/index',
        'console/duty/queue',
        'console/earnings/account',
        'console/earnings/index',
        'console/emergency/ask',
        'console/emergency/show',
        'console/fee-offers/index',
        'console/home',
        'console/office/prescription',
        'console/office/unfinished',
        'console/performance/index',
        'console/profile/edit',
        'console/incidents/list',
        'console/incidents/new',
        'console/incidents/one',
        'console/quality',
        'console/questions/index',
        'console/questions/one',
        'console/recordings/show',
        'console/reports/index',
        'console/reports/show',
        'console/schedule/index',
        'console/settings/security',
        'console/shared-records/index',
        'console/shared-records/item',
        'console/shared-records/person',
        'console/shift-complaints/list',
        'console/shift-complaints/one',
        'console/shifts/index',
        'console/templates/index',
        'console/videos/edit',
        'console/videos/index',
        'console/work/consult',
        'patient/account/access-log',
        'patient/account/add-dependant',
        'patient/account/caregiver-link',
        'patient/account/caregivers',
        'patient/account/consent-renew-person',
        'patient/account/consents',
        'patient/account/data-rights',
        'patient/account/family',
        'patient/account/family-member',
        'patient/account/invitations',
        'patient/account/invite-adult',
        'patient/account/own-account',
        'patient/account/own-account-stay',
        'patient/account/preferences',
        'patient/account/profile',
        'patient/account/sharing',
        'patient/assist/show',
        'patient/booking/doctors',
        'patient/booking/emergency',
        'patient/booking/list',
        'patient/booking/new-doctor',
        'patient/booking/show',
        'patient/booking/start',
        'patient/booking/steps',
        'patient/booking/times',
        'patient/calls/call',
        'patient/calls/code',
        'patient/doctor-chats/show',
        'patient/helper/index',
        'patient/home',
        'patient/instant/start',
        'patient/instant/wait',
        'patient/orders/index',
        'patient/orders/show',
        'patient/payments/dues',
        'patient/payments/index',
        'patient/payments/pay',
        'patient/payments/show',
        'patient/payments/wait',
        'patient/payments/wallet',
        'patient/prescriptions/index',
        'patient/prescriptions/report',
        'patient/prescriptions/report-new',
        'patient/prescriptions/show',
        'patient/recordings/index',
        'patient/recordings/show',
        'patient/referrals/index',
        'patient/referrals/show',
        'patient/services/lab',
        'patient/services/pharmacy',
        'patient/services/start',
        'patient/reviews/one',
        'patient/settings/security',
        'patient/vault/add',
        'patient/vault/alert',
        'patient/vault/index',
        'patient/vault/item',
        'patient/vault/share-new',
        'patient/vault/shares',
        'patient/vault/timeline',
        'patient/vault/value-history',
        'patient/vault/values',
        'patient/videos/index',
        'patient/videos/show',
        // WP-15b: the complaints of a login.
        'shared/complaints/console-list',
        'shared/complaints/console-one',
        'shared/complaints/patient-list',
        'shared/complaints/patient-one',
        // WP-15a: the notice centre, one page file per website.
        'shared/notices/admin',
        'shared/notices/console',
        'shared/notices/patient',
        // WP-15b: writing to us.
        'shared/support/console',
        'shared/support/patient',
    ];

    /**
     * Shares `notices` with the pages of this application. A provider and not a closure, because Inertia tells a
     * provider which page is being built. Once per response factory: one application can serve many requests (the
     * tests, a worker-mode server), and Inertia keeps every provider it is given.
     */
    public static function share(): void
    {
        foreach (Inertia::getShared() as $shared) {
            if ($shared instanceof self) {
                return;
            }
        }

        Inertia::share(new self);
    }

    /** @return array{notices: array{recoveryCodeUsed: int|null}} */
    public function toInertiaProperties(RenderContext $context): array
    {
        return ['notices' => ['recoveryCodeUsed' => self::waiting($context)]];
    }

    /** Removes the notice when $response is a page that showed it. Called with the final answer of the request. */
    public static function spendWhenShown(Request $request, Response $response): void
    {
        if (! $response->isSuccessful() || ! $request->hasSession()) {
            return;
        }

        $page = self::pageOf($response);
        if (in_array(data_get($page, 'component'), self::PAGES, true) && is_int(data_get($page, 'props.notices.recoveryCodeUsed'))) {
            $request->session()->forget(SharedUiProps::RECOVERY_CODE_USED_SESSION_KEY);
        }
    }

    /** The codes left for the page being built: only on a page that draws the banner, for a signed-in user. Reads only. */
    private static function waiting(RenderContext $context): ?int
    {
        $request = $context->request;
        if (! in_array($context->component, self::PAGES, true) || ! $request->user() instanceof User || ! $request->hasSession()) {
            return null;
        }
        $left = $request->session()->get(SharedUiProps::RECOVERY_CODE_USED_SESSION_KEY);

        return is_int($left) ? $left : null;
    }

    /**
     * The Inertia page an answer carries: the JSON of an Inertia visit (marked by the X-Inertia header), or the `page`
     * the root view of a first visit was given. Null for any other answer.
     */
    private static function pageOf(Response $response): mixed
    {
        if ($response instanceof JsonResponse) {
            return $response->headers->has(Header::INERTIA) ? $response->getOriginalContent() : null;
        }
        if ($response instanceof ViewResponse && $response->getOriginalContent() instanceof View) {
            return $response->getOriginalContent()->getData()['page'] ?? null;
        }

        return null;
    }
}
