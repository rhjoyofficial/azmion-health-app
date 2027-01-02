<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Audit;

use App\Modules\Accounts\Support\DoctorShares;

/**
 * What the audit log shows of each kind of thing (plan-WP-24 decision 18). Open: a thing of the office that no patient stands behind; its
 * open values are shown. Every other kind, also one nobody has listed, shows its kind and its id alone. AuditThingsTest asks the tables
 * themselves whether a patient stands behind one that is open here.
 *
 * A reason is free text, so it is shown only for a few kinds that nobody changes because of a patient. For the others the page says that
 * there is one.
 */
final class AuditThings
{
    /** A login: open for one of the office and for some actions only, shown without its id for a patient. */
    public const string LOGIN = 'users';

    public const string PERSON = 'persons';

    /** What is done to a login itself. The rest of its rows are looks at patients, and their reasons can name one. */
    private const array ACTIONS_OF_LOGINS = ['account.', 'audit_log.', 'auth.', 'device_session.', 'partner_login.', 'staff.', 'user.'];

    /** The logins of the office only. Why one was locked, or why somebody searched, can name a patient or an illness. */
    private const string REASONED_LOGINS = 'staff.';

    private const array REASONED = [
        'areas', 'consent_documents', 'coupons', 'departments', 'doctor_document_types', 'duty_shift_members', 'duty_shift_swap_requests', 'duty_shifts',
        'roles', 'setting_changes', 'settings', 'specialities', 'staff_approvals', 'staff_profiles',
    ];

    public const array OPEN = [
        'ai_vendors', 'alarm_phones', 'app_versions', 'areas', 'cms_entries', 'cms_topics', 'consent_documents', 'coupons', 'departments',
        'doctor_calendars', 'doctor_consent_records', 'doctor_credentials', 'doctor_document_types', 'doctor_fee_offers', 'doctors', 'duty_shift_members',
        'duty_shift_swap_requests', 'duty_shifts', 'fee_schedules', 'health_video_topics', 'health_videos', 'helplines', 'hospitals', 'ingredient_decisions',
        'ingredients', 'medicine_import_batches', 'medicine_interactions', 'medicines', 'notification_templates', 'partner_services', 'partner_users',
        'partners', 'payout_holds', 'payout_items', 'payout_runs', 'perk_tiers', 'recording_mode_rules', 'roles', 'rule_sets', 'schedule_exceptions',
        'setting_changes', 'settings', 'settlement_imports', 'specialities', 'staff_approvals', 'staff_profiles', 'token_earn_rules', 'withdrawal_requests',
    ];

    /** What the medical lead may see, as kind and id. */
    private const array CLINICAL = [
        'ai_chat_sessions', 'ai_drafts', 'ai_jobs', 'call_invites', 'call_sessions', 'consult_notes', 'consults', 'critical_alerts', 'danger_sign_checks',
        'doctor_chats', 'follow_up_plans', 'incidents', 'intake_forms', 'observations', 'person_allergies', 'person_conditions', 'prescription_versions',
        'prescriptions', 'quality_reviews', 'recording_requests', 'recordings', 'referrals', 'vault_items', 'voice_notes',
    ];

    /** The other things of patients that somebody may look for by an id. */
    private const array CLOSED = [
        DoctorShares::TABLE, 'account_invitations', 'assist_sessions', 'bookings', 'call_messages', 'caregiver_links', 'checkouts', 'complaints', 'consent_records', 'contact_messages',
        'data_rights_requests', 'device_sessions', 'doctor_earnings', 'export_jobs', 'family_groups', 'family_members', 'files', 'fraud_signals', 'invite_redemptions', 'invoices',
        'legal_holds', 'money_approvals', 'money_differences', 'patient_dues', 'payments', 'perk_credits', 'perk_returns', 'privacy_rules', 'phone_change_requests', 'queue_entries', 'refund_requests', 'refunds', 'reviews', 'service_orders', 'support_tasks',
        'support_threads', 'upload_sessions', 'user_roles', 'user_two_factor', 'wallet_adjustments', 'wallet_payouts',
    ];

    /** @return list<string> the kinds that can be asked for, by their table */
    public static function kinds(bool $clinicalOnly): array
    {
        $kinds = $clinicalOnly ? self::CLINICAL : [...self::OPEN, ...self::CLINICAL, ...self::CLOSED, self::LOGIN];
        sort($kinds, SORT_STRING);

        return $kinds;
    }

    /** May the free words of the reason be shown too? Asked only about an open row. */
    public static function showsReason(string $kind, string $action): bool
    {
        return in_array($kind, self::REASONED, true) || ($kind === self::LOGIN && str_starts_with($action, self::REASONED_LOGINS));
    }

    /** May the values of a row about this kind be shown? For a login only when it is known to be one of the office. */
    public static function isOpen(string $kind, string $action): bool
    {
        return in_array($kind, self::OPEN, true)
            || ($kind === self::LOGIN && array_any(self::ACTIONS_OF_LOGINS, static fn (string $start): bool => str_starts_with($action, $start)));
    }
}
