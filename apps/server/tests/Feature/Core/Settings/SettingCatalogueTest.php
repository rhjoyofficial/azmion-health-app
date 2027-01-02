<?php

declare(strict_types=1);

use App\Core\Audit\AuditField;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\SettingType;
use App\Core\Time\Clock;
use App\Models\User;
use Database\Seeders\Core\AiVendorSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * The settings catalogue against the spec text itself (plan-WP-05 decisions 17 and 19, review R5, R6, R10, R12).
 *
 * `tests/Schema/spec08-settings.json` is written by `python scripts/spec-settings.py` from spec/08 section 2 (never
 * edit it by hand; `--check` in scripts/check.ps1 and CI fails when it drifts). `database/data/settings-catalogue.php`
 * is the one source of the definitions: SettingDefinitionSeeder reads only that file. It returns a list of rows:
 *
 *   key          the setting key
 *   spec_row     the spec/08 key it comes from ('rate_limits.<limiter>' for the 14 limiters and the new limiters of
 *                CATALOGUE_NEW_LIMITERS; null only for a row in CATALOGUE_DEPARTURES)
 *   type         setting_definitions.type
 *   default      the default value (PHP value, stored as JSON)
 *   min, max     setting_definitions.min_value / max_value (null when none)
 *   allowed      setting_definitions.allowed (null when none)
 *   scopes       list of setting_definitions.scope_types names: global, speciality, doctor, area, role
 *   who          the edit permission key (setting_definitions.edit_permission), mapped from the spec Who cell
 *   effect       now | new_records
 *   sensitive    bool
 *   step_up      bool (setting_definitions.needs_step_up)
 *   step_up_class why it needs step-up or not: money | role | brand | spec | none (verifier round 2, owner decision:
 *                every row states it; step_up is true exactly when it is not none)
 *   description  plain English, from the spec row
 */

/** Catalogue rows that are not spec/08 rows, each with the decision that adds it. */
const CATALOGUE_DEPARTURES = [
    'lang.number_grouping' => "Joy's decision J1 (plan-WP-03), carried as a spec change",
    'auth.ticket_minutes' => 'plan-WP-07 R13 owner decision, by CR: life of a sign-up, number change or gate-step ticket',
    'auth.ticket_max_minutes' => 'plan-WP-07 R13 owner decision, by CR: the cap those renewals reach',
    'retention.auth_events.days' => 'plan-WP-07 R26 owner decision, by CR: retention of auth_events and auth_tickets',
    'auth.staff_approval_minutes' => 'WP-09 security review 19 Dec (FIX-1): life of a request that waits for a second admin',
    'auth.admin_grant_cooldown_hours' => 'owner decision B, item 8 (21 Dec): hours a sole admin who locked an admin or removed ADM waits before granting admin power alone',
    // plan-WP-08 decision 47 (by CR): the six account settings that are not limiters.
    'accounts.invite_valid_days' => 'plan-WP-08 decisions 14 and 47: days an invitation stays open',
    'accounts.own_account_wait_days' => 'plan-WP-08 decision 38 (lead, 23 Dec 2026): days another manager may object before an own-account move can be accepted',
    'caregiver.link_end_presets_days' => 'plan-WP-08 decisions 21 and 47: the end dates a patient may pick for a caregiver link',
    'data_rights.export_link_hours' => 'plan-WP-08 decisions 30 and 47: hours an export download link works',
    'data_rights.export_max_downloads' => 'plan-WP-08 decisions 30 and 47: downloads one export allows',
    'accounts.patient_lookup_daily_alert' => 'plan-WP-08 decisions 36 and 47 (review R15): look-ups by one staff user in a day above which admins are told',
    'accounts.dependant_restore_days' => 'plan-WP-08 decisions 47 and 49 (review R26): days a removed dependant can be restored and exported',
    'site.indexing_enabled' => 'plan-WP-10 decision 12 and "Shared base" item 5 (lead decision O4, 22 Dec): search engines stay out until the owner switches this on',
    'site.health_note_text' => 'plan-WP-10 decision 36: the note under every health text of the website, in both languages',
    'apps.android_store_url' => 'plan-WP-10 decision 36: the Google Play address of the app (CR-20); empty shows "Coming soon"',
    'apps.ios_store_url' => 'plan-WP-10 decision 36: the App Store address of the app (CR-20); empty shows "Coming soon"',
    'site.posts_per_page' => 'plan-WP-10 decision 36: posts on one page of the health blog',
    'site.doctors_per_page' => 'plan-WP-10 decision 36: doctors on one page of the public list',
    'site.home_services' => 'plan-WP-10 decision 36: services on the home page, 0 hides them',
    'site.home_doctors' => 'plan-WP-10 decision 36: doctors on the home page, 0 hides them',
    'site.home_posts' => 'plan-WP-10 decision 36: posts on the home page, 0 hides them',
    'site.home_questions' => 'plan-WP-10 decision 36: questions on the home page, 0 hides them',
    'site.feeds_max_age_seconds' => 'plan-WP-10 decision 36: how long a sitemap or robots answer may be kept',
    'site.image_widths' => 'plan-WP-10 decision 36: widths of the small copies of a website picture',
    'site.post_topics_max' => 'plan-WP-10 decision 36: topics on one blog post at most',
    'site.videos_per_page' => 'plan-WP-10 decision 36, group V: videos on one page of the public list',
    'site.video_more_count' => 'plan-WP-10 decision 36, group V: more videos beside a video, 0 hides them',
    // CR-33 (owner decision, 22 Dec 2026).
    'accounts.phone_move_wait_hours' => 'plan-WP-08 decision 37 and CR-33: hours a lost-number request waits before support may approve it',
    // plan-WP-18 decision 48 (by CR): the four vault settings that are not limiters.
    'vault.item_max_pages' => 'plan-WP-18 decisions 9 and 48: pages of one paper',
    'vault.pdf_original_max_mb' => 'plan-WP-18 decisions 7 and 48 and CR-30: the largest original PDF that is kept',
    'vault.share_max_items' => 'plan-WP-18 decisions 39 and 48: papers in one share with a doctor',
    'vault.share_custom_max_hours' => 'plan-WP-18 decisions 39 and 48: the longest share a person may choose',
    'vault.max_open_uploads' => 'review of the uploads, finding 2 (lead, 25 Dec 2026): uploads one login may have open in the vault of one person',
    'vault.values_open' => 'plan-WP-18 decision 48: typing values stays shut until the launch gate is signed',
    'alerts.critical_outcome_minutes' => 'plan-WP-18 decisions 35 and 48: an alert that somebody took and then left',
    'alerts.critical_fold_minutes' => 'plan-WP-18 decisions 28 and 48: values that join one alert',
    'alerts.false_alarm_cooling_minutes' => 'plan-WP-18 decisions 28 and 48: no new alert after a false one, off by default',
    'alerts.adult_limits_min_age_years' => 'plan-WP-18 decisions 27 and 48: the danger limits are those of an adult',
    'alerts.value_max_age_days' => 'plan-WP-18 decisions 27 and 48: an old paper calls no doctor',
    'alerts.wellness_values_alert' => 'plan-WP-18 decisions 27 and 48: values measured at home',
    'vault.max_stored_mb' => 'review of the uploads, finding 2 (lead, 25 Dec 2026): what the vault of one person may hold',
    // CR-28 (owner decision, 22 Dec 2026).
    'data_rights.deletion_wait_days' => 'plan-WP-08 decisions 33 and 47 and CR-28: days between the accept of a deletion and the erasure',
    'doctors.registration_open' => 'plan-WP-11 decision 53: the switch of the public doctor sign-up (decision 5)',
    'doctors.reapply_after_days' => 'plan-WP-11 decision 53: the wait after a rejection (decision 11)',
    'doctors.draft_keep_days' => 'plan-WP-11 decision 53: how long an abandoned draft is kept (decision 11)',
    'doctors.max_specialities' => 'plan-WP-11 decision 53: how many specialities one doctor may have',
    'doctors.document_max_mb' => 'plan-WP-11 decision 53: the size cap of a PDF document (decision 13)',
    'doctors.document_max_pages' => 'plan-WP-11 decision 53: the page cap of a PDF document (decision 13)',
    'doctors.document_max_valid_years' => 'review of W11-B, H2: how far ahead the last day of a document may lie',
    'doctors.own_document_open_hours' => 'plan-WP-11 decision 53: how long a doctor may open an own PDF (decision 14)',
    'doctors.approval.second_approver' => 'plan-WP-11 decision 53: the two-person approval of a doctor, class role',
    'doctors.account_recovery.second_admin_hours' => 'plan-WP-11 decision 53: the window of the two-admin rule on a doctor login (decision 50), class role',
    'retention.doctor_applications.rejected_days' => 'plan-WP-11 decision 53: how long a rejected application is kept (decision 11)',
    'retention.doctor_applications.max_keep_years' => 'plan-WP-11 decision 53: the longest an admin may keep one (decision 11)',
    'retention.payout_accounts.days' => 'plan-WP-13 decision 48: how long the account of a payout is kept',
    'payments.fee.min_taka' => 'plan-WP-11 decision 53: the smallest fee (decision 28), class money',
    'payments.fee.max_taka' => 'plan-WP-11 decision 53: the largest fee (decision 28), class money',
    'shifts.max_hours' => 'plan-WP-11 decision 53: the longest duty shift',
    'booking.max_unpaid' => 'plan-WP-12 decisions 17 and 47: unpaid bookings one login may hold at a time',
    'booking.max_lapsed_per_day' => 'plan-WP-12 decisions 17 and 47: bookings one login may let run out in 24 hours',
    'booking.danger_check_minutes' => 'plan-WP-12 decisions 8 and 47: how long a clear danger check counts',
    'noshow.free_after_doctor_move' => 'plan-WP-19 decision 18: no fee is kept for a time the doctor chose and nobody agreed to, class money',
    'doctor_emergency.tell_office_after' => 'plan-WP-19 decision 19: how often a doctor may be out before the office is told',
    'intake.voice_note.max_mb' => 'plan-WP-12 decisions 24 and 47: the size cap of a voice note',
    'queue.instant.typical_minutes' => 'plan-WP-12 decisions 35 and 47: minutes of one instant consult until 50 have ended',
    'services.commission_bp' => 'plan-WP-22 decision 19: our share of an order at a partner, class money',
    'services.enabled_kinds' => 'plan-WP-22, settings: what can be ordered now',
    'services.pay_minutes_lab' => 'plan-WP-22, settings: how long an order at a lab waits for its payment',
    'services.pay_minutes_medicine' => 'plan-WP-22, settings: how long the price of a pharmacy waits for its payment',
    'services.medicine_orders_open_max' => 'plan-WP-22, settings: how many medicine orders one person may have open',
    'services.answer_hours' => 'plan-WP-22 decision 14: when a partner that has not answered is reminded',
    'services.answer_max_hours' => 'plan-WP-22 decision 14: when an order without an answer ends',
    'services.lab_reports_open' => 'plan-WP-22 decision 18: whether labs may add reports, off until dangerous values are heard',
    'uploads.scan_again_days' => 'plan-WP-25 decision 25: after how long a file that was found clean is scanned again before it is handed out',
    'uploads.scan_signatures_days' => 'plan-WP-25 decision 25: how old the signatures of the scanner may be',
    'uploads.refused_keep_days' => 'plan-WP-25 decision 25: how long a refused file is kept apart',
    'reports.max_rows' => 'plan-WP-24, settings: how many rows a file of a report may have',
    'reports.max_days' => 'plan-WP-24, settings: how many days one report may cover',
    'incidents.tell_at_once' => 'plan-WP-24 decision 16: how bad an incident is when it is told at once',
    'desk.late_hours' => 'plan-WP-24, settings: when a thing on the work desk is late that has no date of its own',
    'services.report_undo_hours' => 'plan-WP-22 decision 17: how long a lab may take its report back',
    'services.report_late_days' => 'plan-WP-22 decision 15: how long after the end a report may still come',
    'services.days_ahead' => 'plan-WP-22, settings: how far ahead a home visit can be asked for',
    'services.windows' => 'plan-WP-22, settings: the parts of the day of a home visit',
    'services.free_cancel_until' => 'plan-WP-22, settings: until when the patient cancels alone',
    'refunds.queue_leave_bp' => 'plan-WP-12 decisions 29 and 47: the share of whoever leaves the instant line before a yes, class money',
    'refunds.queue_leave_after_doctor_bp' => 'plan-WP-12 decisions 29 and 47: the share after the yes of a doctor, class money',
    'referral.valid_days' => 'plan-WP-12 decision 43: how long a referral waits for the answer and the booking of the patient',
    'videos.upload_hours' => 'plan-WP-23 decision 25: how long an upload may go on after a break (decision 1)',
    'videos.unfinished_per_person' => 'plan-WP-23 decision 25: videos of one person that are not sent yet (decision 4)',
    'videos.uploads_per_month' => 'plan-WP-23 decision 25: uploads of one doctor in a month (decision 4)',
    'videos.source_keep_days' => 'plan-WP-23 decision 25: how long the original stays after the publication (decision 11)',
    'videos.unused_keep_days' => 'plan-WP-23 decision 25: when an unused video or its files go (decision 26)',
    'videos.min_free_gb' => 'plan-WP-23 decision 25: the room that stays free for every other file (decision 4)',
    'retention.video_reports.years' => 'plan-WP-23 decision 25: answered reports; spec/02 names the 2 years',
    'notifications.sms_by_notice' => 'plan-WP-15 decisions 10 and 41: which notices also go out as SMS, class money',
    'sms.per_second' => 'plan-WP-15 decisions 2 and 41: the brake for ordinary SMS',
    'sms.daily_parts' => 'plan-WP-15 decisions 6 and 41: the SMS parts of a day, per pot, class money',
    'sms.per_person' => 'plan-WP-15 decisions 6 and 41: the SMS of an hour and a day to one login',
    'complaints.reopen_days' => 'plan-WP-15 decisions 27 and 41: how long a person may say that our answer did not solve it',
    'support.open_hours' => 'plan-WP-15 decisions 22, 23 and 41: when our people read and call back',
    'support.auto_close_days' => 'plan-WP-15 decisions 21 and 41: when a chat closes by itself',
    'support.alarm_phones' => 'plan-WP-15 decisions 34 and 41: who is woken by a danger word',
    'fraud.codes_per_day' => 'plan-WP-25 decision 21: so many codes asked for one number in a day raise a line for a person to look at',
    'fraud.codes_per_network_day' => 'plan-WP-25 decision 21: the same for a network, which many phones share',
    'fraud.quiet_days' => 'plan-WP-25 decision 23: how long a decided line stays quiet',
    'retention.brake_rows' => 'plan-WP-25 decision 9: above so many rows the nightly deletion stops',
    'retention.brake_percent' => 'plan-WP-25 decision 9: above such a part of the table it stops',
    'retention.brake_least_rows' => 'plan-WP-25 decision 9: so few rows never stop it',
    'monitoring.repeat_minutes' => 'plan-WP-26 part 26g: when a service that is still down is told again',
    'retention.service_checks.days' => 'plan-WP-25: how long the minute checks of the services stay',
    'retention.backups.days' => 'plan-WP-25 decision 3 (there backup.keep_days): under this name a shorter time takes a second person',
    'backup.full_weekday' => 'plan-WP-25 decision 2: the day of the full copy',
    'backup.drill_weekday' => 'plan-WP-25 decision 6: the day of the restore',
    'retention.contact_messages.days' => 'plan-WP-15 decisions 40 and 41: the messages of the contact page',
    'reviews.min_to_show' => 'plan-WP-15 decisions 38 and 41: with fewer reviews nothing is shown of a doctor',
    'reviews.group_size' => 'plan-WP-15 decisions 38 and 41: the number of a doctor moves by so many at once',
    'payments.enabled' => 'plan-WP-13 decisions 2 and 47: the switch of the office for new payments',
    'payments.min_minutes_left' => 'plan-WP-13 decisions 6 and 47: no payment in the last minutes of the kept time',
    'payments.check_plan' => 'plan-WP-13 decisions 12 and 47: when the bank is asked again',
    'payments.unknown_after_minutes' => 'plan-WP-13 decisions 13 (S2) and 47: how long the bank may not know a number',
    'payments.held_hours' => 'plan-WP-13 decisions 15 and 47: the clock of a held payment',
    'payments.nightly_check_limit' => 'plan-WP-13 decisions 42 and 47: the size of one night',
    'refunds.retry_count' => 'plan-WP-13 decisions 25 and 47: tries of one refund',
    'refunds.signal_count' => 'plan-WP-13 decisions 45 and 47: repeated refunds',
    'refunds.send_after_minutes' => 'plan-WP-13 decisions 23 and 47: the wait before a refund leaves',
    'refunds.on_its_way_days' => 'plan-WP-13 decision 24, changed on 28 Dec 2026: when finance looks at a refund that has not arrived',
    'documents.issuer' => 'plan-WP-13 decisions 35 and 47: who stands on a receipt',
    'reconciliation.red_after_days' => 'plan-WP-13 decisions 41 and 47: when an open difference turns red',
    'rx.signing_enabled' => 'plan-WP-17 decisions 8 and 41: the switch of signing, class role',
    'rx.unsigned_remind_minutes' => 'plan-WP-17 decisions 25 and 41: when a doctor who has not signed is reminded',
    'rx.unsigned_office_minutes' => 'plan-WP-17 decisions 25 and 41: when the office hears of it',
    'rx.changed_unread_minutes' => 'plan-WP-17 decisions 17, 26 and 41: an unopened change or note on the list of the office',
    'rx.weight_below_age' => 'plan-WP-17 decisions 7 and 41: whose weight is asked',
    'rx.pregnancy_from_age' => 'plan-WP-17 decisions 7 and 41: from which age pregnancy is asked',
    'rx.pregnancy_to_age' => 'plan-WP-17 decisions 7 and 41: up to which age pregnancy is asked',
    'rx.ask_above_units' => 'plan-WP-17 decisions 5 and 41: the amount at which the page asks "Really?"',
    'rx.check_address' => 'plan-WP-17 decisions 31 and 41: the address in the QR of a prescription, class role',
    'followup.report_answer_hours' => 'plan-WP-17 decisions 39 and 41: a report without an answer on the list of the office',
    'reminders.medicine_max_days' => 'plan-WP-17 decisions 37 and 41: the longest reminder of a medicine without an end',
    'reminders.medicine_end_notice_days' => 'plan-WP-17 decisions 37 and 41: the notice before that end',
    'ai.brief_minutes_before' => 'plan-WP-20 decision 11: when the brief for the doctor is made',
    'ai.breaker_open_seconds' => 'plan-WP-20 decision 10: the pause after too many faults of the AI',
    'ai.missing_piece_minutes' => 'plan-WP-20 decision 15: how long the drafts wait for a piece of the recording that does not come',
    'ai.max_new_drafts' => 'plan-WP-20 decision 20: how often the drafts of one consult are written anew',
    'ai.answer_seconds' => 'plan-WP-20 decision 3: how long a task for the AI may take, by what it does',
    'ai.helper.answer_seconds' => 'plan-WP-21 decision 5: how long a question of a patient waits for the AI',
    'ai.helper.quiet_hours' => 'plan-WP-21 decision 24: when a talk with the helper closes by itself',
    'ai.helper.sends_per_day' => 'plan-WP-21, routes: talks sent to a doctor, the danger ones apart',
    'helper.rewording' => 'plan-WP-21 point 19: may the AI say an approved text in simpler words, off until the test phrases of point 20 were passed',
    'doctor_chat.answer_hours' => 'plan-WP-19 decision 24 and plan-WP-21 decision 16: when a chat turns red, a promise to nobody',
    'doctor_chat.danger_answer_minutes' => 'plan-WP-21 decision 16: the same for a chat with a danger sign',
    'noshow.doctor_busy_extra_minutes' => 'plan-WP-16 decision 11: how long a doctor may still be in the call before, class money',
    'calls.enabled' => 'plan-WP-16 decisions 8 and 42: the door of the video call',
    'calls.enough_minutes' => 'plan-WP-16 decisions 17 and 42: when a call without an answer counts as held, class money',
    'calls.office_answer_hours' => 'plan-WP-16 decisions 11 and 42: when a consult that waits for the office turns red',
    'calls.open_before_minutes' => 'plan-WP-16 decision 42: when the waiting room opens',
    'calls.chat_before_minutes' => 'plan-WP-16 decisions 19 and 42: from when the two write to each other',
    'calls.guest_read_after_minutes' => 'plan-WP-16 decisions 6 and 42: how long a guest still reads after the call',
    'calls.invite_number_days' => 'plan-WP-16, beside the call 18: how long the number of an invitation stays after the consult is closed',
    'calls.max_people' => 'plan-WP-16 decision 42: people in one call',
    'calls.video_lines' => 'plan-WP-16 decision 42: the picture a camera sends',
    'calls.video_kbps' => 'plan-WP-16 decision 42: what a camera sends at most',
    'calls.reconnect_seconds' => 'plan-WP-16 decision 42: how long a lost connection may take',
    'calls.max_minutes' => 'plan-WP-16 decision 42: the longest call',
    'recordings.copy_hours' => 'plan-WP-16 decisions 31 and 42: how long a copy for watching is kept after it was last played',
    'recordings.request_days' => 'plan-WP-16 decisions 36 and 42: how long a recording can be watched after a request',
    'calls.consent_talk_minutes' => 'plan-WP-16 decisions 24 and 42: how long the talk about a consent by voice may take',
    'calls.spoken_consent_seconds' => 'plan-WP-16 decisions 24 and 42: how long the doctor has to ask once more on the recording',
    'recordings.piece_minutes' => 'plan-WP-16 decisions 23 and 42: how long one piece of a recording is',
    'recordings.track_wait_seconds' => 'plan-WP-16 decisions 8 and 42: how long the gate waits for a voice to run into a file',
    'recordings.min_free_gb' => 'plan-WP-16 decisions 25 and 42: what recordings leave free for prescriptions',
    'recordings.wait_seconds' => 'plan-WP-16 decisions 26 and 42: when the doctor may begin without a recording',
    'coupons.enabled' => 'plan-WP-14 decision 1: the switch of discount codes, class money',
    'invite.enabled' => 'plan-WP-14 decision 7: the switch of invites, class money',
    'invite.max_rewards' => 'plan-WP-14 decision 7: rewards of one inviter in the window, class money',
    'invite.reward_window_days' => 'plan-WP-14 decision 7: the window of invite.max_rewards, class money',
    'tokens.max_earn_bp' => 'plan-WP-14: the most that tokens of one purchase may give back, class money',
    'tokens.returned_min_days' => 'plan-WP-14 decision 4: how long tokens that came back stay good at least, class money',
    'perks.doctor_signal' => 'plan-WP-14: when finance sees a doctor whose consults our discounts paid, class money',
];

/** Limiters that are not in spec/08's list, each a `rate_limits.<limiter>` row of its own, with its decision. */
const CATALOGUE_NEW_LIMITERS = [
    'media' => 'plan-WP-09 decision 28 (plan-WP-10 R5): picture requests per IP, so pictures never spend the public bucket',
    'site' => 'plan-WP-10 decision 10: page views of the public website per IP',
    'site_search' => 'plan-WP-10 decision 10 (lead amendment of 17 Dec 2026): doctor searches per IP, the spec number of guest search',
    'site_video' => 'plan-WP-10 decision 24a: pieces of public health videos per IP, at most 1 MB each',
    'invites' => 'plan-WP-08 decisions 14 and 41: invitations per inviter',
    'invite_sms' => 'plan-WP-08 decisions 14 and 41 (review R5): invitation SMS per invitee phone, never the sign-in code budget',
    'nid_save' => 'plan-WP-08 decisions 7 and 41 (review R14): NID save tries per account',
    'birth_date_tries' => 'plan-WP-26, the walks with a real login: new birth dates of one person per login, so nobody finds the birth date of a holder by trying relations',
    'patient_lookup' => 'plan-WP-08 decisions 36 and 41 (review R15): patient look-ups per staff user',
    'upload_pages' => 'plan-WP-18 decision 47: pages sent per user, apart from the uploads that are opened',
    'vault_values' => 'plan-WP-18 decisions 26 and 47: values typed per user',
    'vault_files' => 'plan-WP-18 decision 47 (R16): pictures and PDFs opened per user, so they never spend the bucket api',
    'doctor_registration' => 'plan-WP-11 decision 5: new doctor applications per IP',
    'danger_check' => 'plan-WP-12 decision 11: danger checks per user or IP, never the bucket of bookings',
    'video_upload' => 'plan-WP-23 decision 25: pieces of a film sent, per person',
    'video_play' => 'plan-WP-23 decision 25: plays and pieces of a video for signed-in people, per person',
    'video_reports' => 'plan-WP-23 decision 25: reports of a video, per person',
    'otp_number_day' => 'plan-WP-15 decisions 6 and 41: one-time codes to one number in 24 hours, all purposes together',
    'qr_check_number' => 'plan-WP-17 decisions 35 and 41: wrong six-digit numbers on the page that checks a prescription',
    'support_write' => 'plan-WP-15 decision 41: messages to support and complaints, per user',
    'support_number' => 'plan-WP-15 decision 23: whole phone numbers shown to one of our people, chats and tasks together',
    'contact' => 'plan-WP-15 decisions 32 and 41: messages of the contact page, per IP',
    'call_token' => 'plan-WP-16, routes: coming into a call, per user',
    'call_write' => 'plan-WP-16, routes: what a person does in a call, per user',
    'call_numbers' => 'plan-WP-16, routes: quality numbers of a call, per user',
    'call_code' => 'plan-WP-16, routes: tries of the code of an invitation, per user and per IP',
    'webhook_calls' => 'plan-WP-16 decision 9: messages of the call server, per IP',
    'service_orders' => 'plan-WP-22, settings: orders placed at partners, per user',
    'partner_actions' => 'plan-WP-22, settings: what a login of a partner does with orders, per user',
    'emergency_access' => 'plan-WP-19, settings: records opened in an emergency, per user',
    'coupon_check' => 'plan-WP-14 decision 8: wrong discount codes, per user and per IP',
];

/** Rows spec/08's section would make sensitive that every app must read before sign-in (plan-WP-09 decision 52 c). */
const CATALOGUE_NOT_SENSITIVE = [
    'app.min_version' => 'published by /meta/app-config to every app before sign-in',
    'app_lock.background_seconds' => 'published by /meta/app-config to every app before sign-in (keeps its step-up)',
];

/** Ranges that differ from spec/08 on purpose: [min, max]. */
const CATALOGUE_RANGE_CHANGES = [
    // plan-WP-09 decision 52 d (lead decision of 18 Dec 2026): every refusal stays inside the re-encoder's 256 MiB.
    'uploads.max_original_mb' => [1, 100],
    // plan-WP-16 decision 5: shorter than the call server remembers who was taken out (TokenLifeTest).
    'calls.token_minutes' => [2, 20],
];

/** Defaults that differ from spec/08 on purpose (plan-WP-05 decision 17, R5, R6). */
const CATALOGUE_DEFAULT_CHANGES = [
    // plan-WP-16 question 1 (26 Dec): the picture of a call one year, its sound five.
    'retention.recordings_video.years' => 1,
    'brand.name_bn' => 'দরদী',     // CR-16 (13 Dec) sets the Bangla name; spec/08 still says empty
    'brand.logo_file' => null,       // null = the bundled mark in public/brand (R6)
    // plan-WP-07 O2: 60 code sends per IP per hour (mobile carrier NAT); spec/08's example says 10.
    'rate_limits.otp_send' => ['per_device' => [10, 60], 'per_ip' => [60, 60], 'per_phone' => [5, 60]],
    // plan-WP-07 B-A5: the sign-in checks also count per IP, with their own number (carrier NAT, as O2).
    'rate_limits.otp_verify' => ['per_phone' => [5, 30], 'per_ip' => [60, 60]],
    'rate_limits.pin_verify' => ['per_account' => [5, 30], 'per_ip' => [60, 60]],
    'rate_limits.second_step' => ['per_account' => [5, 30], 'per_ip' => [60, 60]],
    'rate_limits.two_factor' => ['per_account' => [5, 5], 'per_ip' => [60, 60]],
    // plan-WP-09 decision 28: a new limiter, so its default is this plan's (about a hundred first-time page views a
    // minute from one carrier address).
    'rate_limits.media' => [1200, 1],
    // plan-WP-10 decision 10: page views (carrier NAT puts many phones behind one address), and searches at the 60 a minute
    // spec/03 8.3 gives guest doctor search.
    'rate_limits.site' => [300, 1],
    'rate_limits.site_search' => [60, 1],
    // plan-WP-10 decision 24a: 240 pieces of 1 MB a minute, about 12 people on standard behind one carrier address.
    'rate_limits.site_video' => [240, 1],
    // plan-WP-08 decision 47: four new limiters, so their defaults are this plan's.
    'rate_limits.invites' => [10, 1440],
    'rate_limits.invite_sms' => ['per_phone' => [1, 1440]],
    'rate_limits.nid_save' => [3, 1440],
    // plan-WP-26, the walks with a real login.
    'rate_limits.birth_date_tries' => [5, 1440],
    'rate_limits.patient_lookup' => [30, 60],
    // plan-WP-18 decision 48.
    'rate_limits.upload_pages' => [300, 60],
    'rate_limits.vault_files' => [600, 1],
    'rate_limits.vault_values' => [60, 60],
    // plan-WP-11 decision 5 and R7 point 6: a new limiter, ten applications a day from one address (one hospital or one
    // mobile carrier is one address).
    'rate_limits.doctor_registration' => [10, 1440],
    // plan-WP-12 decision 11: a new limiter, one check a second.
    'rate_limits.danger_check' => [60, 1],
    // plan-WP-23 decision 25: three new limiters, per person. 600 pieces an hour are 4.8 GB.
    'rate_limits.video_upload' => [600, 60],
    'rate_limits.video_play' => [240, 1],
    'rate_limits.video_reports' => [10, 60],
    // plan-WP-19: a new limiter, five records in an hour.
    'rate_limits.emergency_access' => [5, 60],
    // plan-WP-22: a new limiter, twenty orders an hour.
    'rate_limits.service_orders' => [20, 60],
    'rate_limits.partner_actions' => [120, 60],
    // plan-WP-15 decision 6: a new limiter, the ceiling of what one number may cost in a day.
    'rate_limits.otp_number_day' => ['per_phone' => [10, 1440]],
    // plan-WP-17 decision 33: many phones share one address in Bangladesh, so 120 checks a minute and not 30; decision 35: wrong numbers.
    'rate_limits.qr_verify' => [120, 1],
    'rate_limits.qr_check_number' => ['per_hour' => [5, 60], 'per_day' => [30, 1440]],
    // plan-WP-17 decision 1: prescriptions have letters of their own.
    'documents.number_prefix' => ['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'CRN', 'prescription' => 'RX'],
    'rate_limits.support_write' => [20, 60],
    'rate_limits.support_number' => [60, 60],
    'rate_limits.contact' => [5, 60],
    // plan-WP-16, routes: five new limiters.
    'rate_limits.call_token' => [12, 1],
    'rate_limits.call_write' => [60, 1],
    'rate_limits.call_numbers' => [10, 1],
    'rate_limits.call_code' => ['per_account' => [10, 60], 'per_ip' => [60, 60]],
    'rate_limits.webhook_calls' => [600, 1],
    // plan-WP-14 decision 8: a new limiter; only wrong codes count.
    'rate_limits.coupon_check' => ['per_account' => [10, 10], 'per_ip' => [60, 60]],
    // plan-WP-23 decisions 4 and 25: a film of 15 minutes from a phone is larger than the 500 MB of spec/08.
    'videos.max_upload_mb' => 2000,
    // Browser walk of WP-11, L3: the words "(Sample)" of the design file stood on the page of the reviewer.
    'doctors.approval_checklist' => ['BMDC number checked', 'degree certificate seen', 'NID seen', 'photo matches', 'speciality evidence', 'signed terms'],
];

/** brand.colour_tokens.text is the Figma design-system value, not spec/08's #1B1F23 (R5, owner decision). */
const CATALOGUE_TEXT_COLOUR = '#0F1B2A';

/** The three ai_vendors keys AiVendorSeeder writes (decision 21); each ai.adapter.* may name one of them (decision 18). */
const CATALOGUE_AI_VENDOR_KEYS = ['fake', 'self_hosted_stt', 'test_vendor'];

/** Allowed lists the spec states in words, not as a list (decision 17 "Allowed lists", spec/08 check 10). */
const CATALOGUE_ALLOWED_LISTS = [
    'two_step.roles_may_disable' => ['PAT', 'FAD', 'DOC', 'DUT'],
    'lang.enabled' => ['bn', 'en'],
    'consult.types' => ['video', 'audio'],
    // plan-WP-08 decision 6 (by CR): photo leaves the list; no persons column and no screen hold a photo.
    'accounts.profile_required_fields' => ['name', 'birth_date', 'sex', 'area', 'blood_group', 'preferred_language'],
    // The checkout purpose types of spec/02 M08 (checkouts_purpose_type_check).
    'documents.invoice_purposes' => ['booking', 'doctor_chat', 'package', 'plan', 'service_order', 'wallet_topup', 'fee_difference'],
];

/*
 * Step-up (R10 as widened by verifier rounds 1 and 2). spec/08 section 0, "Who" column: "Money settings and
 * role-related settings need a fresh second step". A setting needs step-up when spec/08 marks it "(step-up)", when its
 * type is money_taka, or when it is in the list below. The list is the whole catalogue swept by that rule:
 * - money: its value changes an amount of money (a fee, share, refund, kept fee, discount, reward or payout), who bears
 *   it, where it goes, when or whether it is paid out, or the window or switch that decides whether a fee is kept or
 *   refunded and whether a discount or reward is given;
 * - role: its value names roles, may be overridden per role (scope R), sets how fresh the second step itself is, or
 *   sets what a role may do, or for how long, in another person's record or on another person's behalf;
 * - brand: the brand settings (spec/03 M11, CR-12; R10); spec: marked "(step-up)" by spec/08 and none of the above.
 * Every catalogue row states its class (step_up_class); the test derives the class again from these lists and the
 * two must agree for all 213 rows. The sweep test keeps the lists honest: a row with class none that sits in a money
 * section, is bp or money_taka, has scope R, or whose key or description speaks of money or roles fails the build
 * unless it is named in CATALOGUE_NOT_MONEY_OR_ROLE with its reason.
 */
const CATALOGUE_STEP_UP_MONEY = [
    // plan-WP-12 decision 47: what somebody who leaves the instant line gets back.
    'refunds.queue_leave_bp', 'refunds.queue_leave_after_doctor_bp',
    'payments.money_model', 'payments.platform_fee_bp', 'services.commission_bp', 'services.free_cancel_until', 'payments.discount_borne_by', 'payments.gateway_fee_on_refund',
    'payments.sslcommerz_ipn_ips', // which senders may tell us a payment is paid
    'refunds.patient_cancel_full_hours', 'refunds.patient_cancel_late_bp', 'refunds.doctor_no_show_bp',
    'refunds.not_enough_service_bp', 'refunds.instant_queue_timeout_bp', 'refunds.destination',
    'noshow.free_after_doctor_move', // plan-WP-19 decision 18
    'noshow.patient_grace_minutes', 'noshow.doctor_grace_minutes', 'noshow.patient_fee_kept_bp',
    'payouts.schedule', 'payouts.run_weekday', 'payouts.earnings_hold_days', 'payouts.bank_change_cooloff_hours',
    'tokens.per_taka', 'tokens.default_earn_per_taka', 'tokens.expiry_days', 'tokens.max_redeem_bp',
    'invite.reward_tokens', 'invite.reward_tokens_new_user',
    'perks.enabled', 'loyalty.enabled', 'loyalty.window_days', 'loyalty.stack_with_perk',
    'fraud.rewards_per_device_days', // how often one device may take a coupon or an invite reward
    'ai.daily_budget_usd_micros', 'ai.usd_to_bdt_rate', // company spend on AI vendors
    'dues.allowed',
    // Verifier round 2: windows outside the money sections that decide whether a fee is kept or refunded.
    'noshow.doctor_busy_extra_minutes', // how much later a doctor who is still in the call before counts as missing (plan-WP-16 decision 11)
    'calls.enough_minutes', // from so many minutes on a consult without an answer counts as held, and its fee is kept
    'queue.instant.max_wait_minutes', // after this wait with no doctor the instant fee is refunded
    'followup.report_window_days', // inside this window a report follow-up is free
    'booking.reschedule_min_hours', // the cancel window too: up to this many hours a booking may be cancelled
    'payments.fee.min_taka', 'payments.fee.max_taka', // plan-WP-11 decision 28: the bounds of every fee (departure rows)
    'notifications.sms_by_notice', 'sms.daily_parts', // plan-WP-15 decision 41: what we spend on SMS (departure rows)
    // plan-WP-13 decision 47: "changing one needs the PIN, as every money setting does".
    'payments.enabled', 'payments.min_minutes_left', 'payments.check_plan', 'payments.unknown_after_minutes', 'payments.held_hours',
    'payments.nightly_check_limit', 'refunds.retry_count', 'refunds.signal_count', 'refunds.send_after_minutes', 'refunds.on_its_way_days', 'documents.issuer',
    'reconciliation.red_after_days',
    // plan-WP-14: what we give away, and when somebody looks at it.
    'invite.enabled', 'invite.max_rewards', 'invite.reward_window_days',
    'coupons.enabled', 'tokens.max_earn_bp', 'tokens.returned_min_days', 'perks.doctor_signal',
];

const CATALOGUE_STEP_UP_ROLE = [
    'two_step.roles_may_disable', 'sessions.staff_idle_minutes', 'app_lock.background_seconds', 'sessions.step_up_minutes',
    // Verifier round 2: what a role may do, or for how long, in another person's record or on their behalf.
    'hw.assist_session_hours', 'access.emergency_minutes', 'access.consult_window_days', 'caregiver.may_share_recordings',
    'videos.doctor_needs_approval',
    // Verifier round 3 (owner decision): the same rule, applied to every row it fits.
    'rx.sign_session_max_hours', 'recordings.patient_replay_days', 'accounts.own_account_age',
    'access.emergency_notify_patient', 'access.emergency_review_days',
    // plan-WP-09 decision 52 a: the 13 sign-in limits guard the step-up itself (a hijacked session that does not know
    // the PIN could otherwise loosen the limits that protect it, or stop every staff sign-in; T44).
    'otp.valid_minutes', 'otp.max_attempts', 'pin.max_attempts', 'pin.lock_minutes', 'pin.daily_lock_attempts',
    'pin.resets_per_7_days', 'rate_limits.otp_send', 'rate_limits.otp_verify', 'rate_limits.pin_verify',
    'rate_limits.second_step', 'rate_limits.two_factor', 'rate_limits.otp_number_day', 'sessions.mobile_max_days', 'sessions.mobile_idle_days',
    // WP-09 step 4 (brief-S4 item 7): how long a second admin may approve a phone change or a second step reset of
    // another admin; a hijacked session could otherwise stretch the window it waits in (security value, class role).
    'auth.staff_approval_minutes',
    // Owner decision B, item 8: how long a sole admin who lowered the admin count waits before granting admin power
    // alone; a hijacked session could otherwise shorten it (security value, class role).
    'auth.admin_grant_cooldown_hours',
    // plan-WP-08 decisions 46 and 47 (lead decision O2, 21 Dec 2026): how long someone may act in another person's
    // record (caregiver end dates, the restore window of a removed dependant) and the insider look-up alarm of AD-09.
    'caregiver.link_end_presets_days', 'accounts.dependant_restore_days', 'rate_limits.patient_lookup',
    'accounts.patient_lookup_daily_alert',
    // plan-WP-11 decisions 50 and 53: each guards a two-person rule, so a hijacked session must not loosen it.
    'doctors.approval.second_approver', 'doctors.account_recovery.second_admin_hours',
    // Shared base of WP-10 and WP-11 (lead decision of 22 Dec): opens the website to search engines. Not class brand:
    // the settings editor refuses that class and /admin/brand writes the brand.* keys only, so no page could write it.
    'site.indexing_enabled',
    // plan-WP-10 decision 36 (lead decision O5): a link on the public home page, so a stolen session cannot change it.
    'apps.android_store_url', 'apps.ios_store_url',
    // CR-33: the time an owner has to stop a move of their account to another number; a hijacked session could end it.
    'accounts.phone_move_wait_hours',
    // CR-28: how long a person can come back after an accepted deletion.
    'data_rights.deletion_wait_days',
    // Decision 38: the days another manager has to stop the hand-over of a child's record; a hijacked session could end them.
    'accounts.own_account_wait_days',
    // plan-WP-17 decision 41: a stolen session must not open signing, nor send every pharmacy to another address. The plan says
    // class brand for the address; the settings editor refuses that class, as with site.indexing_enabled.
    'rx.signing_enabled', 'rx.check_address', 'vault.values_open',
];

/** Rows the sweep flags that are neither money nor role, each with its reason (class none). */
const CATALOGUE_NOT_MONEY_OR_ROLE = [
    'rate_limits.emergency_access' => 'plan-WP-19: how often a record is opened in an emergency; each opening asks for the second step itself',
    'noshow.doctor_flag_after_count' => 'an alert count for operations; no money moves on it',
    'doctor_emergency.tell_office_after' => 'an alert count for operations (plan-WP-19 decision 19); no money moves on it',
    'booking.max_unpaid' => 'how many unpaid holds one login may have (plan-WP-12 decision 17); no money moves on it',
    'booking.max_lapsed_per_day' => 'how many holds may run out before new ones are refused (plan-WP-12 decision 17); no money moves on it',
    'pass.decision_minutes' => 'time to answer a pass; no answer takes the cancel path, whose money is refunds.*',
    'doctors.approval_checklist' => 'what an admin checks before approving a doctor; it gives no role a power over another person\'s record',
    'doctors.credential_warn_days' => 'credential warning window',
    'quality.sample_bp' => 'share of consults sampled for quality review, not money',
    'services.answer_max_hours' => 'how long an order waits for its partner; what goes back is everything, by the rule of the plan',
    'services.pay_minutes_medicine' => 'how long the price of a pharmacy waits while the patient pays; an unpaid order ends, no money moves',
    'services.pay_minutes_lab' => 'how long an order at a lab waits while the patient pays; an unpaid order ends, no money moves',
    'booking.hold_minutes' => 'how long a slot waits while the patient pays; an unpaid hold is released, no money moves',
    'booking.max_reschedules' => 'how often a booking may move; a move keeps the fee, and cancelling is booking.reschedule_min_hours and refunds.*',
    'booking.doctor_drop_hold_minutes' => 'how long the slot waits for a call-back; money back is the doctor\'s enough-service answer and refunds.not_enough_service_bp',
    'calls.token_minutes' => 'life of a call join token (a credential, not reward tokens)',
    'rate_limits.call_token' => 'plan-WP-16: places in a call for each minute, no key and no role',
    'rate_limits.coupon_check' => 'how many wrong codes somebody may type; no money moves on it',
    'text.max_chars' => 'length of free text fields',
    'retention.finance.years' => 'how long finance records are kept; no money moves on it',
    'ai.adapter.stt_batch' => 'which vendor adapter runs a capability (system wiring, sensitive), not a role power or money',
    'ai.adapter.stt_live' => 'which vendor adapter runs a capability (system wiring, sensitive), not a role power or money',
    'ai.adapter.llm' => 'which vendor adapter runs a capability (system wiring, sensitive), not a role power or money',
    'ai.adapter.ocr' => 'which vendor adapter runs a capability (system wiring, sensitive), not a role power or money',
    'recordings.default_mode' => 'whether new consults record audio or video; no role gains access by it',
    'calls.invite_code.expiry_minutes' => 'life of an unused call invite code; the caregiver\'s place in the call ends with the call',
    'family.max_members' => 'size of a family group',
    'sessions.patient_web_idle_minutes' => 'a patient\'s own sign-in, not another person\'s record',
    'fraud.max_accounts_per_device' => 'a fraud signal threshold; it raises a signal, it gives or takes no money',
];

/** Key prefixes the sweep's words catch that are neither money nor role, with the reason. */
const CATALOGUE_NOT_MONEY_OR_ROLE_PREFIXES = [
    'retention.' => 'how long data is kept (spec/08 section 2.16); it gives no role a power and moves no money',
];

/** spec/08 sections that hold money settings: fees, refunds and no-shows, perks and loyalty, fee difference and dues. */
const CATALOGUE_MONEY_SECTIONS = ['2.3', '2.4', '2.11', '2.15', '2.19'];

/** Sensitive: money, security and AI vendor settings (spec/08 section 1, decision 17). */
const CATALOGUE_SENSITIVE_SECTIONS = ['2.3', '2.10', '2.15', '2.19'];

const CATALOGUE_SENSITIVE_PATTERNS = [
    '/^(refunds|noshow)\..*_bp$/', '/^shifts\.rate\./', '/^payouts\./', '/^ai\.vendor_mode$/', '/^ai\.adapter\./',
    '/^ai\.daily_budget_usd_micros$/', '/^ai\.usd_to_bdt_rate$/', '/^system\.sample_mode$/',
    '/^uploads\.allowed_types$/', '/^files\.url_minutes$/',
];

/** Rows that are not in spec/08 and hold personal data: the audit log shows no value of them. */
const CATALOGUE_SENSITIVE_DEPARTURES = [
    'support.alarm_phones' => 'plan-WP-15 decisions 34 and 41: private numbers of our people',
];

const CATALOGUE_SCOPE_NAMES = ['G' => 'global', 'S' => 'speciality', 'D' => 'doctor', 'A' => 'area', 'R' => 'role'];

/** @return array<string, array<string, mixed>> */
function catalogueSpecRows(): array
{
    /** @var array<string, array<string, mixed>> */
    return json_decode((string) file_get_contents(base_path('tests/Schema/spec08-settings.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array<string, mixed>> catalogue rows by key */
function catalogueRows(): array
{
    $file = base_path('database/data/settings-catalogue.php');
    if (! is_file($file)) {
        throw new RuntimeException('database/data/settings-catalogue.php does not exist yet');
    }

    /** @var list<array<string, mixed>> $rows */
    $rows = require $file;
    $byKey = [];
    foreach ($rows as $row) {
        $byKey[(string) $row['key']] = $row;
    }

    return $byKey;
}

/** The spec row of a catalogue row: the limiter row for rate_limits.*, else the row with the same key. */
function catalogueSpecFor(string $key): ?array
{
    $spec = catalogueSpecRows();

    return str_starts_with($key, 'rate_limits.') ? ($spec['rate_limits.<limiter>'] ?? null) : ($spec[$key] ?? null);
}

/** Decision 17: Who cell -> one edit permission key. */
function catalogueExpectedPermission(array $spec): string
{
    $who = $spec['who'];
    sort($who);

    return match (true) {
        $spec['who_adm_now'], $who === ['ADM', 'ML'], $who === ['ADM', 'CE', 'ML'] => 'settings.edit_clinical',
        $who === ['ADM'] => 'settings.edit',
        $who === ['ML'] => 'settings.edit_medical_lead',
        $who === ['ADM', 'CE'] => 'settings.edit_content',
        default => 'unmapped Who '.implode(', ', $spec['who']),
    };
}

/** Objects compared by key, not key order (jsonb and the yardstick reorder keys); lists keep their order. */
function catalogueNormal(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(catalogueNormal(...), $value);
}

function catalogueMatches(string $key, array $patterns): bool
{
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $key) === 1) {
            return true;
        }
    }

    return false;
}

it('reads spec/08: 196 rows, the limiter row as 14 limiters', function (): void {
    $spec = catalogueSpecRows();

    expect($spec)->toHaveCount(196)
        ->and($spec['rate_limits.<limiter>']['limiters'])->toHaveCount(14);
});

it('holds 421 definitions with unique keys and every field', function (): void {
    $file = base_path('database/data/settings-catalogue.php');
    expect(is_file($file))->toBeTrue('database/data/settings-catalogue.php does not exist yet');

    /** @var list<array<string, mixed>> $rows */
    $rows = require $file;
    $fields = ['key', 'spec_row', 'type', 'default', 'min', 'max', 'allowed', 'scopes', 'who', 'effect', 'sensitive', 'step_up', 'step_up_class', 'description'];
    $problems = [];
    foreach ($rows as $i => $row) {
        $missing = array_diff($fields, array_keys($row));
        $extra = array_diff(array_keys($row), $fields, ['personal']);
        if ($missing !== [] || $extra !== []) {
            $problems[] = ($row['key'] ?? "row {$i}").': missing ['.implode(',', $missing).'] extra ['.implode(',', $extra).']';
        }
        if (! is_string($row['description'] ?? null) || trim($row['description']) === '') {
            $problems[] = ($row['key'] ?? "row {$i}").': no description';
        }
    }

    expect($rows)->toHaveCount(421)
        ->and(array_unique(array_column($rows, 'key')))->toHaveCount(421)
        ->and($problems)->toBe([]);
});

it('names every setting that says something about a person, so that the logs and the history never hold it whole', function (): void {
    $rows = catalogueRows();
    $personal = array_keys(array_filter($rows, fn (array $row): bool => array_key_exists('personal', $row)));
    // Looks like a person, a number or an address, and is none: each with its reason.
    $public = [
        'brand.name_en' => 'our own name', 'brand.name_bn' => 'our own name', 'brand.support_phone' => 'our public number',
        'documents.issuer' => 'the company on its papers', 'sms.per_person' => 'a count', 'rate_limits.contact' => 'a count',
        'rx.check_address' => 'the web address printed on every prescription',
    ];
    $looks = array_keys(array_filter($rows, fn (array $row): bool => in_array($row['type'], ['text', 'text_list', 'json'], true)
        && preg_match('/phone|mail|contact|address|name|person|owner|staff|people|issuer|holder/', $row['key']) === 1));

    expect(array_values(array_diff($looks, array_keys($public), $personal)))->toBe([], 'say in the catalogue whether it is personal, or add it here with its reason')
        ->and($personal)->toBe(Setting::PERSONAL);
    foreach ($personal as $key) {
        expect($rows[$key]['personal'])->toBeTrue()->and($rows[$key]['sensitive'])->toBeTrue()
            ->and((new Setting)->newFromBuilder(['key' => $key])->auditFields()['value'])->toBe(AuditField::Personal);
    }
});

it('has every spec row exactly once (the limiter row as its 14 keys) and nothing else but named departures', function (): void {
    $rows = catalogueRows();
    $spec = catalogueSpecRows();
    $problems = [];

    foreach ($spec as $specKey => $entry) {
        $want = $specKey === 'rate_limits.<limiter>'
            ? array_map(fn (string $l): string => "rate_limits.{$l}", array_keys($entry['limiters']))
            : [$specKey];
        foreach ($want as $key) {
            if (! isset($rows[$key])) {
                $problems[] = "{$key}: missing";
            } elseif ($rows[$key]['spec_row'] !== $specKey) {
                $problems[] = "{$key}: spec_row {$rows[$key]['spec_row']}, want {$specKey}";
            }
        }
    }
    foreach ($rows as $key => $row) {
        $known = catalogueSpecFor($key) !== null
            && (! str_starts_with($key, 'rate_limits.') || isset($spec['rate_limits.<limiter>']['limiters'][substr($key, 12)])
                || array_key_exists(substr($key, 12), CATALOGUE_NEW_LIMITERS));
        if (! $known && ! array_key_exists($key, CATALOGUE_DEPARTURES)) {
            $problems[] = "{$key}: not a spec/08 row and not a named departure";
        }
        if (array_key_exists($key, CATALOGUE_DEPARTURES) && $row['spec_row'] !== null) {
            $problems[] = "{$key}: a departure has spec_row null";
        }
    }

    expect($problems)->toBe([]);
});

it('follows the spec for type, scopes, effect and edit permission (decision 17)', function (): void {
    $problems = [];

    foreach (catalogueRows() as $key => $row) {
        $spec = catalogueSpecFor($key);
        if ($spec === null) {
            continue; // departures, checked below
        }
        $type = $spec['type'];
        $scopes = array_map(fn (string $s): string => CATALOGUE_SCOPE_NAMES[$s], $spec['scopes']);
        $effect = $spec['effect'] === 'new' ? 'new_records' : 'now';
        $permission = catalogueExpectedPermission($spec);
        $haveScopes = $row['scopes'];
        sort($scopes);
        sort($haveScopes);

        if ($row['type'] !== $type) {
            $problems[] = "{$key}: type {$row['type']}, spec {$type}";
        }
        if ($haveScopes !== $scopes) {
            $problems[] = "{$key}: scopes ".implode(',', $haveScopes).', spec '.implode(',', $scopes);
        }
        if ($row['effect'] !== $effect) {
            $problems[] = "{$key}: effect {$row['effect']}, spec {$effect}";
        }
        if ($row['who'] !== $permission) {
            $problems[] = "{$key}: who {$row['who']}, want {$permission}";
        }
    }

    expect($problems)->toBe([]);
});

/** The step-up class the lists above give a catalogue row (money, role, brand, spec or none). */
function catalogueStepUpClass(string $key): string
{
    $spec = catalogueSpecFor($key);

    return match (true) {
        // A departure row (no spec row) is role when the list names it (WP-09 step 4: auth.staff_approval_minutes).
        in_array($key, CATALOGUE_STEP_UP_ROLE, true) => 'role',
        // A departure row is money when the list names it (plan-WP-11 decision 28: the two fee bounds).
        $spec === null => in_array($key, CATALOGUE_STEP_UP_MONEY, true) ? 'money' : 'none',
        str_starts_with($key, 'brand.') => 'brand',
        $spec['type'] === 'money_taka' || in_array($key, CATALOGUE_STEP_UP_MONEY, true) => 'money',
        $spec['step_up'] => 'spec',
        default => 'none',
    };
}

it('marks step-up and sensitive settings as decision 17 and R10 say', function (): void {
    $problems = [];

    foreach (catalogueRows() as $key => $row) {
        $spec = catalogueSpecFor($key);
        $class = catalogueStepUpClass($key);
        $stepUp = $class !== 'none';
        if (($row['step_up_class'] ?? null) !== $class) {
            $problems[] = "{$key}: step_up_class ".var_export($row['step_up_class'] ?? null, true).", want {$class}";
        }
        if ($spec !== null && ($spec['step_up'] || $spec['type'] === 'money_taka') && ! $stepUp) {
            $problems[] = "{$key}: spec/08 marks it step-up or it is money_taka";
        }
        $sensitive = array_key_exists($key, CATALOGUE_SENSITIVE_DEPARTURES) || $spec !== null
            && (in_array($spec['section'], CATALOGUE_SENSITIVE_SECTIONS, true) || catalogueMatches($key, CATALOGUE_SENSITIVE_PATTERNS))
            && ! array_key_exists($key, CATALOGUE_NOT_SENSITIVE);

        if ($row['step_up'] !== $stepUp) {
            $problems[] = "{$key}: step_up ".var_export($row['step_up'], true).', want '.var_export($stepUp, true);
        }
        if ($row['sensitive'] !== $sensitive) {
            $problems[] = "{$key}: sensitive ".var_export($row['sensitive'], true).', want '.var_export($sensitive, true);
        }
    }

    expect($problems)->toBe([]);
});

it('classifies every catalogue row, and step-up is true exactly when the class is not none (verifier round 2)', function (): void {
    $classes = ['money', 'role', 'brand', 'spec', 'none'];
    $problems = [];

    foreach (catalogueRows() as $key => $row) {
        if (! in_array($row['step_up_class'] ?? null, $classes, true)) {
            $problems[] = "{$key}: no step_up_class";
        } elseif ($row['step_up'] !== ($row['step_up_class'] !== 'none')) {
            $problems[] = "{$key}: step_up ".var_export($row['step_up'], true)." with class {$row['step_up_class']}";
        }
    }

    expect($problems)->toBe([])
        ->and(count(catalogueRows()))->toBe(421)
        // plan-WP-09 decision 52: the 13 sign-in limits move from none to role, and rate_limits.media is none.
        // WP-09 step 4: auth.staff_approval_minutes moves from none to role. Item 8 of decision B: auth.admin_grant_cooldown_hours, role.
        // Shared base of WP-10 and WP-11: site.indexing_enabled joins, class role (29 to 30).
        // plan-WP-10 decision 10: rate_limits.site and rate_limits.site_search join, class none (139 to 141).
        // plan-WP-10 decision 36: the twelve website settings join, ten of class none (141 to 151), the two store addresses role (30 to 32).
        // plan-WP-10 group V: rate_limits.site_video, site.videos_per_page and site.video_more_count join, class none (151 to 154).
        ->and(collect(catalogueRows())->countBy('step_up_class')->sortKeys()->all())
        // plan-WP-10: 17 new rows, two of them role; plan-WP-08: 13 new rows, seven of them role (its decisions 38 and 47, CR-28, CR-33).
        // plan-WP-11 decision 53: 16 new rows, two of class money, two of class role, twelve of class none.
        // plan-WP-18 decision 48 and the review of the uploads, finding 2: eight new rows of class none (172 to 180).
        // plan-WP-12 decision 47: five rows, all of class none. plan-WP-23 decision 25: ten, all of class none.
        // plan-WP-13 decision 47: eleven, all of class money (44 to 55), and the days a refund may be on its way (56).
        // plan-WP-15 decision 41, 15b: seven, all of class none, and the limiter of the whole numbers.
        // plan-WP-16 decisions 11 and 42: seventeen new rows, calls.enough_minutes and noshow.doctor_busy_extra_minutes of class money, the others none; calls.invite_number_days, none.
        // plan-WP-19 decisions 18 and 19: one of class money, one none.
        // WP-13b: how long the account of a payout is kept, class none.
        // plan-WP-14: five, four of class money, the limiter of wrong codes none.
        // All joined, counted from the file.
        // plan-WP-15 15b: eight more of class none (support, complaints, contact page, alarm phones).
        // plan-WP-17 decision 41: thirteen, two of class role, eleven of class none.
        // plan-WP-22: thirteen, two of class money, eleven of class none; with 22b two hours for the answer of a partner.
        // plan-WP-20a: three, all of class none.
        // plan-WP-16b, decisions 25, 31, 36 and 42: eight, all of class none.
        // WP-12c: referral.valid_days, class none; plan-WP-15c: two of the reviews, class none.
        // 18b, plan-WP-18 decision 48: eight, vault.values_open of class role, the others none.
        // plan-WP-14: five, four of class money and one of class none.
        // plan-WP-24, 24a: three, all of class none.
        // plan-WP-21: five of the helper, all of class none.
        // plan-WP-25 decision 9: the three of the brake and the days of the service checks, class none.
        // plan-WP-19 decision 22: the limiter of the emergency access, class none.
        // plan-WP-25 decision 9: the three of the brake and the days of the service checks, class none; decisions 1 to 6: three of the backups.
        // plan-WP-25 decisions 21 and 23: the three of the list of misuse, class none.
        // plan-WP-25 decision 25: the three of the scan of uploaded files, class none.
        // plan-WP-26 part 26g: the pause between two messages of the watch, class none.
        // plan-WP-26, the walks with a real login: the limit of tried birth dates, class none.
        ->toBe(['brand' => 5, 'money' => 72, 'none' => 298, 'role' => 45, 'spec' => 1]);
});

it('sweeps the whole catalogue for money and role settings: each needs step-up or is named with its reason (spec/08 section 0)', function (): void {
    $listed = [...CATALOGUE_STEP_UP_MONEY, ...CATALOGUE_STEP_UP_ROLE];
    $words = '/refund|fee|paid|pay|charg|money|taka|discount|token|reward|wallet|price|cost|free\\b|role|permission|cancel'
        .'|record|access|family|caregiver|dependant|replay|session/i';
    $problems = [];

    foreach (catalogueRows() as $key => $row) {
        $spec = catalogueSpecFor($key);
        $named = array_key_exists($key, CATALOGUE_NOT_MONEY_OR_ROLE)
            || collect(array_keys(CATALOGUE_NOT_MONEY_OR_ROLE_PREFIXES))->contains(fn (string $prefix): bool => str_starts_with($key, $prefix));
        $flagged = $spec !== null && ($spec['type'] === 'money_taka' || $spec['type'] === 'bp'
            || in_array($spec['section'], CATALOGUE_MONEY_SECTIONS, true)
            || in_array('role', $row['scopes'], true)
            || preg_match($words, $key.' '.$row['description']) === 1);

        if ($flagged && ! $row['step_up'] && ! $named) {
            $problems[] = "{$key}: looks like money or role but has no step-up and no named reason";
        }
        if ($named && $row['step_up']) {
            $problems[] = "{$key}: named as neither money nor role but needs step-up";
        }
    }
    foreach ([...$listed, ...array_keys(CATALOGUE_NOT_MONEY_OR_ROLE)] as $key) {
        if (! array_key_exists($key, catalogueRows())) {
            $problems[] = "{$key}: listed but not in the catalogue";
        }
    }

    expect($problems)->toBe([])
        ->and(collect(catalogueRows())->where('step_up', true)->count())->toBe(123); // plan-WP-14: codes, three of invites, earning, returned tokens and the signal; plan-WP-22: the share of a partner order, and until when all of the money goes back; plan-WP-18 decision 48: vault.values_open; plan-WP-19 decision 18: money back after a move by the doctor; plan-WP-17 decision 41: signing and the address in the QR; plan-WP-12 decision 47: two shares of the instant line; plan-WP-16 decision 11: noshow.doctor_busy_extra_minutes; plan-WP-15 decision 41: SMS for each notice, SMS parts per day, codes to one number a day; plan-WP-13 decision 24: refunds.on_its_way_days, decision 47: eleven; plan-WP-11 decision 53: four; plan-WP-10: the two store addresses; CR-33: accounts.phone_move_wait_hours; CR-28: data_rights.deletion_wait_days; decision 38: accounts.own_account_wait_days
});

it('keeps the departure rows as decided (J1)', function (): void {
    $row = catalogueRows()['lang.number_grouping'];

    expect($row['type'])->toBe('enum')
        ->and($row['default'])->toBe('lakh')
        ->and($row['allowed'])->toBe(['lakh', 'international'])
        ->and($row['scopes'])->toBe(['global'])
        ->and($row['who'])->toBe('settings.edit')
        ->and($row['effect'])->toBe('now');
});

it('keeps the WP-07 departure rows as decided (R13, R26)', function (): void {
    $rows = catalogueRows();
    $want = [
        'auth.ticket_minutes' => [30, 10, 120],
        'auth.ticket_max_minutes' => [60, 15, 240],
        'retention.auth_events.days' => [90, 30, 3650],
    ];

    foreach ($want as $key => [$default, $min, $max]) {
        expect($rows[$key])->toMatchArray([
            'spec_row' => null, 'type' => 'int', 'default' => $default, 'min' => $min, 'max' => $max,
            'scopes' => ['global'], 'who' => 'settings.edit', 'effect' => 'now',
            'sensitive' => false, 'step_up' => false, 'step_up_class' => 'none',
        ]);
    }
});

it('sends codes 60 times per IP per hour by default, a named change from spec/08 (plan-WP-07 O2)', function (): void {
    $spec = catalogueSpecRows()['rate_limits.<limiter>']['limiters']['otp_send'];
    $row = catalogueRows()['rate_limits.otp_send'];

    expect($spec['per_ip'])->toBe([10, 60])
        ->and($row['default']['per_ip'])->toBe([60, 60])
        ->and($row['default']['per_phone'])->toBe($spec['per_phone'])
        ->and($row['default']['per_device'])->toBe($spec['per_device']);
});

it('counts the sign-in checks per IP at 60 per hour by default, the spec pair kept per phone or account (plan-WP-07 B-A5)', function (string $limiter, string $main): void {
    $spec = catalogueSpecRows()['rate_limits.<limiter>']['limiters'][$limiter];
    $row = catalogueRows()["rate_limits.{$limiter}"];

    expect($row['default'])->toBe([$main => $spec, 'per_ip' => [60, 60]]);
})->with([
    ['otp_verify', 'per_phone'],
    ['pin_verify', 'per_account'],
    ['second_step', 'per_account'],
    ['two_factor', 'per_account'],
]);

it('has the spec defaults, ranges and allowed lists, apart from the named default changes', function (): void {
    $problems = [];
    $spec = catalogueSpecRows();

    foreach (catalogueRows() as $key => $row) {
        $entry = catalogueSpecFor($key);
        if ($entry === null) {
            continue;
        }
        $type = $entry['type'];
        $want = str_starts_with($key, 'rate_limits.') ? ($spec['rate_limits.<limiter>']['limiters'][substr($key, 12)] ?? null) : $entry['default'];

        if (array_key_exists($key, CATALOGUE_DEFAULT_CHANGES)) {
            $want = CATALOGUE_DEFAULT_CHANGES[$key];
        } elseif ($key === 'brand.colour_tokens') {
            $want['text'] = CATALOGUE_TEXT_COLOUR;
        }
        if ($type === 'json' && is_array($want)) {
            // spec/08 writes the Bangla sample text as "..."; the catalogue holds real Bangla text there.
            foreach ($want as $k => $v) {
                if ($v === '...') {
                    $have = $row['default'][$k] ?? null;
                    if (! is_string($have) || preg_match('/\p{Bengali}/u', $have) !== 1) {
                        $problems[] = "{$key}.{$k}: must hold Bangla sample text";
                    }
                    $want[$k] = $have;
                }
            }
        }
        if (catalogueNormal($row['default']) !== catalogueNormal($want)) {
            $problems[] = "{$key}: default ".json_encode($row['default'], JSON_UNESCAPED_UNICODE).', spec '.json_encode($want, JSON_UNESCAPED_UNICODE);
        }
        [$min, $max] = CATALOGUE_RANGE_CHANGES[$key] ?? [$entry['min'], $entry['max']];
        if (in_array($type, ['int', 'bp', 'money_taka', 'duration'], true) && ($row['min'] !== $min || $row['max'] !== $max)) {
            $problems[] = "{$key}: range {$row['min']} to {$row['max']}, want {$min} to {$max}";
        }
        if ($type === 'enum') {
            $allowed = str_starts_with($key, 'ai.adapter.') ? CATALOGUE_AI_VENDOR_KEYS : $entry['allowed'];
            $have = is_array($row['allowed']) ? $row['allowed'] : [];
            sort($allowed);
            sort($have);
            if ($have !== $allowed) {
                $problems[] = "{$key}: allowed ".implode(',', $have).', spec '.implode(',', $allowed);
            }
        }
        if (isset($entry['items']) && ($row['min'] !== $entry['items'][0] || $row['max'] !== $entry['items'][1])) {
            $problems[] = "{$key}: item count {$row['min']} to {$row['max']}, spec {$entry['items'][0]} to {$entry['items'][1]}";
        }
        if ($type === 'int_list' && isset($entry['each'])
            && catalogueNormal($row['allowed']) !== catalogueNormal(['item_min' => $entry['each'][0], 'item_max' => $entry['each'][1]])) {
            $problems[] = "{$key}: each item ".json_encode($row['allowed']).', spec '.json_encode($entry['each']);
        }
        if (isset(CATALOGUE_ALLOWED_LISTS[$key]) && $row['allowed'] !== CATALOGUE_ALLOWED_LISTS[$key]) {
            $problems[] = "{$key}: allowed ".json_encode($row['allowed']).', want '.json_encode(CATALOGUE_ALLOWED_LISTS[$key]);
        }
    }
    $logo = catalogueRows()['brand.logo_file'];
    if ($logo['allowed'] !== ['nullable' => true]) {
        $problems[] = 'brand.logo_file: allowed must be {"nullable": true} (R6)';
    }

    expect($problems)->toBe([]);
});

it('has no default that breaks its own definition', function (): void {
    $problems = [];

    foreach (catalogueRows() as $key => $row) {
        $problem = SettingType::from((string) $row['type'])->problem($row['default'], $row['min'], $row['max'], $row['allowed']);
        if ($problem !== null) {
            $problems[] = "{$key}: {$problem}";
        }
    }

    expect($problems)->toBe([]);
});

it('has a place for step-up on every definition: needs_step_up boolean NOT NULL default false (migration 001210)', function (): void {
    $column = DB::selectOne(
        "SELECT udt_name, is_nullable, column_default FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'setting_definitions' AND column_name = 'needs_step_up'",
    );

    expect($column)->not->toBeNull()
        ->and($column->udt_name)->toBe('bool')
        ->and($column->is_nullable)->toBe('NO')
        ->and($column->column_default)->toBe('false');

    DB::table('setting_definitions')->insert([
        'key' => 'test.step_up_default', 'group' => 'test', 'type' => 'bool', 'default_value' => 'true',
        'edit_permission' => 'settings.edit', 'takes_effect' => 'now', 'is_sensitive' => false,
        'description_en' => 'Test row.', 'scope_types' => '{global}',
    ]);
    $definition = SettingDefinition::query()->findOrFail('test.step_up_default');
    expect($definition->needs_step_up)->toBeFalse();
});

it('seeds exactly the 421 catalogue rows, step-up and its class included', function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $rows = catalogueRows();
    $problems = [];

    $stored = DB::table('setting_definitions')->get()->keyBy('key');
    foreach ($rows as $key => $row) {
        $db = $stored[$key] ?? null;
        if ($db === null) {
            $problems[] = "{$key}: not seeded";

            continue;
        }
        $scopes = $row['scopes'];
        $want = [
            'type' => $row['type'],
            'default_value' => $row['default'],
            'min_value' => $row['min'],
            'max_value' => $row['max'],
            'allowed' => $row['allowed'],
            'scope_types' => '{'.implode(',', $scopes).'}',
            'edit_permission' => $row['who'],
            'takes_effect' => $row['effect'],
            'is_sensitive' => $row['sensitive'],
            'needs_step_up' => $row['step_up'],
            'step_up_class' => $row['step_up_class'],
            'description_en' => $row['description'],
        ];
        $have = [
            'type' => $db->type,
            'default_value' => json_decode((string) $db->default_value, true),
            'min_value' => $db->min_value === null ? null : json_decode((string) $db->min_value, true),
            'max_value' => $db->max_value === null ? null : json_decode((string) $db->max_value, true),
            'allowed' => $db->allowed === null ? null : json_decode((string) $db->allowed, true),
            'scope_types' => $db->scope_types,
            'edit_permission' => $db->edit_permission,
            'takes_effect' => $db->takes_effect,
            'is_sensitive' => $db->is_sensitive,
            'needs_step_up' => $db->needs_step_up ?? null,
            'step_up_class' => $db->step_up_class ?? null,
            'description_en' => $db->description_en,
        ];
        foreach ($want as $column => $value) {
            if (catalogueNormal($have[$column]) !== catalogueNormal($value)) {
                $problems[] = "{$key}.{$column}: ".json_encode($have[$column], JSON_UNESCAPED_UNICODE).', want '.json_encode($value, JSON_UNESCAPED_UNICODE);
            }
        }
    }

    expect($stored)->toHaveCount(421)
        ->and($problems)->toBe([]);
});

it('asks a fresh step-up, class role, for auth.staff_approval_minutes (WP-09 step 4, brief-S4 item 7)', function (): void {
    expect(catalogueRows()['auth.staff_approval_minutes'])->toMatchArray([
        'spec_row' => null, 'type' => 'int', 'default' => 60, 'min' => 10, 'max' => 1440,
        'scopes' => ['global'], 'who' => 'settings.edit', 'effect' => 'now',
        'sensitive' => false, 'step_up' => true, 'step_up_class' => 'role',
    ]);
});

it('says the logo is PNG only, in the catalogue and in the words of both languages (plan-WP-09 decision 25)', function (): void {
    $texts = ['catalogue' => (string) catalogueRows()['brand.logo_file']['description']];
    foreach (['en', 'bn'] as $locale) {
        /** @var array<string, string> $words */
        $words = json_decode((string) file_get_contents(lang_path("json/settings_catalogue/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
        $texts["{$locale} label"] = $words['settings_catalogue.brand.logo_file.label'];
        $texts["{$locale} description"] = $words['settings_catalogue.brand.logo_file.description'];
    }

    expect(array_filter($texts, fn (string $text): bool => stripos($text, 'svg') !== false))->toBe([])
        ->and($texts['catalogue'])->toContain('PNG only')
        ->and($texts['en description'])->toContain('PNG only')
        ->and($texts['bn description'])->toContain('শুধু PNG')
        ->and($texts['bn description'])->not->toMatch('/[০-৯]/u');
});

it('keeps the new limiter rate_limits.media as plan-WP-09 decision 28 says', function (): void {
    expect(catalogueRows()['rate_limits.media'])->toMatchArray([
        'spec_row' => 'rate_limits.<limiter>', 'type' => 'json', 'default' => [1200, 1], 'min' => 1, 'max' => 10000,
        'scopes' => ['global'], 'who' => 'settings.edit', 'effect' => 'now',
        'sensitive' => true, 'step_up' => false, 'step_up_class' => 'none',
    ]);
});

it('takes uploads.max_original_mb up to 100, not 200 (plan-WP-09 decision 52 d)', function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
    $settings = app(SettingsService::class);

    expect(fn () => $settings->set('uploads.max_original_mb', 101, SettingScope::global(), 'Too large'))->toThrow(InvalidSettingValue::class);
    $settings->set('uploads.max_original_mb', 100, SettingScope::global(), 'The largest allowed');
    expect($settings->int('uploads.max_original_mb'))->toBe(100);
});

it('passes every registered save check (cross-setting and format) on the full set of defaults', function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    // ai.adapter.* defaults name the seeded `fake` vendor (decision 21); the AI module's check reads ai_vendors.
    $this->seed(AiVendorSeeder::class);
    $settings = app(SettingsService::class);
    $now = app(Clock::class)->now();
    $problems = [];
    $checks = 0;

    foreach (app()->tagged(SettingsService::CROSS_CHECKS) as $check) {
        expect($check)->toBeInstanceOf(CrossSettingCheck::class);
        $checks++;
        foreach ($check->keys() as $key) {
            if (! isset(catalogueRows()[$key])) {
                $problems[] = $check::class." names {$key}, which is not defined";

                continue;
            }
            $problem = $check->problem($key, $settings->fresh($key), SettingScope::global(), $now, $settings);
            if ($problem !== null) {
                $problems[] = $check::class." on {$key}: {$problem}";
            }
        }
    }

    // 23: BrandLogoFile joins (AdminServiceProvider, plan-WP-09 decision 25); its default null passes.
    // 24: StoreAddress joins (WebServiceProvider, plan-WP-10 decision 36); its empty default passes.
    // 25: ExportLinkWithinRetention joins (AccountsServiceProvider, plan-WP-08 decision 47); 24 hours within 7 days.
    // 26: DeletionWaitWithinSecurityLog joins (AccountsServiceProvider, plan-WP-08 decision 51); 60 days within 90.
    // 29: the fee range, the days free times are made ahead and the wait after a rejection (DoctorsServiceProvider,
    // plan-WP-11 decision 53 and R7 (5)).
    // 31: ShareCustomMaxCoversPresets and UploadTargetReadable join (VaultServiceProvider, plan-WP-18 decision 48).
    // 32: VersionsFitTheFolder joins (EducationServiceProvider, plan-WP-23 decision 6); 15 minutes at 720 fit into 1 GB.
    // 34: SmsByNotice and SmsAmounts join (Core provider, plan-WP-15 decision 41).
    // 36: DocumentIssuer and PaymentCheckPlan join (Core provider, plan-WP-13 decisions 12 and 35).
    // 37: AlarmPhones joins (Core provider, plan-WP-15 decision 34).
    // 39: RxCheckAddress (Core provider) and RxNumbers (PrescriptionsServiceProvider) join (plan-WP-17 decision 41).
    // 40: VendorModeIsTheCeiling joins (AIServiceProvider, plan-WP-20 "Settings").
    // 42: FoldWithinAcknowledge and ValuesOpenNeedsSms join (VaultServiceProvider, 18b of plan-WP-18 decision 48).
    // 43: DoctorSignalNumbers joins (Core provider, plan-WP-14).
    // 44: RecordingFloorBelowVideoFloor joins (Core provider, plan-WP-16 decision 25).
    // 46: VisitWindows and ReportsWaitForAlarms join (ServicesServiceProvider, plan-WP-22).
    // 47: DoctorChatIsFree joins (Core provider, plan-WP-21).
    // 48: AnswerHoursInOrder joins (ServicesServiceProvider, 22b).
    // 47: DoctorChatIsFree is gone, a chat with a doctor can be paid (WP-21b).
    // 48: LooksKeptAsLongAsTheRecord joins (Core provider, plan-WP-25 decision 7).
    // 49: RealPatientsNeedEveryEraser joins (Core provider, plan-WP-26 part 9).
    expect($checks)->toBe(49)
        ->and($problems)->toBe([]);
});

it('waits 60 days before an accepted deletion ends, never under 14 or over 90, for new acceptances only (CR-28)', function (): void {
    expect(catalogueRows()['data_rights.deletion_wait_days'])->toMatchArray([
        'spec_row' => null, 'type' => 'int', 'default' => 60, 'min' => 14, 'max' => 90,
        'scopes' => ['global'], 'who' => 'settings.edit', 'effect' => 'new_records',
        'sensitive' => false, 'step_up' => true, 'step_up_class' => 'role',
    ]);
});
