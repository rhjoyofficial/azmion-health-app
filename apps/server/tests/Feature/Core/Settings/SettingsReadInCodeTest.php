<?php

declare(strict_types=1);

use App\Core\DataRights\Retention\RetentionRules;
use Database\Seeders\Core\SettingDefinitionSeeder;

/*
 * spec/08 section 5: every key read in code is defined, and every defined key is read (plan-WP-05 decision 20).
 *
 * "Read" = a literal key passed to SettingsService (`$settings->`, `$this->settings->`, `app(SettingsService::class)->`
 * with get, fresh, bool, int, string, file, enum, list, json, set or valuesFrom), found in app/ with comments left out.
 * SampleMode reads system.sample_mode the same way. A key built at run time ("rate_limits.{$name}") cannot be seen:
 * read such keys through a constant list that this test can check, or name them literally.
 *
 * The second half cannot pass before the feature work packages: SETTINGS_NOT_READ_YET holds every defined key no code
 * reads yet. It may only shrink: a key that code starts to read must leave it (the test fails until it does), and
 * SETTINGS_NOT_READ_YET_MAX is lowered with it, never raised (a NEW definition added by CR joins the list with it, as
 * plan-WP-07's auth.ticket_minutes, auth.ticket_max_minutes and retention.auth_events.days did). WP-26 empties the list.
 */

// plan-WP-09 decision 28: rate_limits.media (read at run time by name, like its 14 siblings) joins with its definition.
// WP-09: brand.support_phone (BrandController, group D) and lang.staff_default (UiPreferences) are read now: 181 to 179.
// plan-WP-10 decision 10: rate_limits.site and rate_limits.site_search (read by name like the others) join: 178 to 180.
// plan-WP-10 decision 36: twelve website settings join; the groups of round 2 read them: 180 to 192.
// plan-WP-10 group D: CmsImageCopies reads site.image_widths and low_data.image_max_kb: 192 to 190.
// plan-WP-10 group T: SetCmsEntryTopics reads site.post_topics_max: 190 to 189.
// plan-WP-10 group A: the pages read the two store addresses, the health note, the page size of the blog and the four counts
// of the home page: 189 to 181.
// plan-WP-10 group V: the video pages read videos.enabled and videos.disclaimer_text; rate_limits.site_video joins: 178 to 177.
// plan-WP-08 decision 47: the ten new definitions join with their definitions (the four limiters are read at run time
// by name; the six others leave as the WP-08 code that reads them lands, step 1 and waves 1 and 2): 178 to 188.
// plan-WP-08 decision 49: PersonAccess reads accounts.dependant_restore_days (the restore window): 188 to 187.
// plan-WP-08 step 2 group A: family.max_members, accounts.invite_valid_days, caregiver.may_share_recordings and
// caregiver.link_end_presets_days are read now: 187 to 183.
// plan-WP-08 step 2 group D2: accounts.patient_lookup_daily_alert is read now (Support\StaffLookups): 183 to 182.
// plan-WP-08 step 2 group D1: the settings of data requests and exports are read now: 182 to 178.
// The same group: accounts.phone_move_evidence_days is read now (Jobs\PurgePhoneMoveEvidenceJob): 178 to 177.
// plan-WP-11 decision 53: its 15 definitions join before the code that reads them: 178 to 193.
// plan-WP-11 decision 36: slots.generate_ahead_days is read by ReconcileSlots now: 193 to 192.
// 1K-b: OwnDocumentWindow reads doctors.own_document_open_hours: 192 to 191.
// The join of the application (A) and the fees with the public list (C): nine keys are read now: 191 to 182.
// Group D reads consult.default_minutes and slots.keep_past_days: 182 to 180.
// Group E1 reads shifts.max_hours and the three shift rates: 180 to 176.
// WP-08 and WP-11 joined, counted from the list: 175.
// plan-WP-11 group B: the review page reads doctors.approval_checklist: 171 to 170.
// plan-WP-11 decision 50: RecoveryPairRule reads doctors.account_recovery.second_admin_hours: 170 to 169.
// plan-WP-18 decision 48: the six new definitions of the vault join (169 to 175). The two limiters are read at run time by
// name; the four others leave as the vault code that reads them lands.
// plan-WP-18 decision 7: AddOriginalPdf reads vault.pdf_original_max_mb: 175 to 174.
// plan-WP-18 group A: OpenUpload reads uploads.target_kb, OpenUploadRequest vault.item_max_pages: 174 to 172.
// plan-WP-18 group D: ShareItemsWithDoctor reads vault.share_max_items, ShareEnd the two windows of a share: 172 to 169.
// WP-10 joined (its videos and website settings are read), counted from the list: 169.
// plan-WP-12 step 1: booking, its rules and the reading time of a doctor are read now (12 keys), two new rows wait: 169 to 159.
// plan-WP-12 group E: HealthRecordYears reads the years of the health record: 158 to 157.
// The groups of WP-12a joined: BookingWay reads coverage.outside_text, SaveVoiceNote the two limits of a recording: 157 to 154.
// plan-WP-23 decision 25: its ten definitions join, videos.min_free_gb is read at once (Education FilmRoom), and the groups A to C
// read the upload, the film cutter and the pages of the videos. 23b reads how long files and reports stay.
// All joined, counted from the list: 155.
// WP-15a: 156. rate_limits.otp_number_day is new and is read by its name at run time like the other limits (Core/Http/RateLimits).
// The quiet hours are read by Core/Notify/QuietHours: 155.
// The check of notifications.sms_by_notice reads reminders.before_consult_minutes: 154. Its effect comes with the reminders (group A).
// The reminders read the minutes of "remind me again", the nightly clean-up the days of the messages and the notices: 151.
// plan-WP-13 step 1: seven of its eleven definitions wait for the groups; the model of money, who bears a discount and the threshold
// of the second person are read now: 155 to 159.
// 13a group A: NoticeController reads payments.sslcommerz_ipn_ips (ForgedNoticeTest shows what a changed list does): 159 to 158.
// WP-13a group C reads four of them, and refunds.on_its_way_days is read from its first day: four less.
// plan-WP-13 group D: the papers read who issues them, the letters of their numbers and the purposes with an invoice,
// and the grouping of long numbers by its name: four less.
// 13a and 15a joined: 146.
// 13a group E: the night reads payments.nightly_check_limit (CompareBatch): one less.
// 13a group E: the line on the page of finance reads reconciliation.red_after_days (NightLine): one less.
// plan-WP-15 15b: the three limiters of support and the contact page are read at run time by name: three more.
// The complaints and the clean-up of the contact messages read their three: 144 to 146.
// plan-WP-16 step 1: the call reads six rows that waited (138), its five limiters join.
// plan-WP-12 decision 42: CheckNoShows reads noshow.doctor_flag_after_count: one less.
// WP-13b: PassMoneyDesk asks whether a due is allowed and how much a person may owe: two less.
// WP-13b: money of a wallet waits as long as a new account of a doctor: one less.
// plan-WP-17 decision 41: its thirteen definitions join; writing, checking, signing and the list of what waits read eight of them
// and five of before, five of its own wait: the same number, counted from the list.
// 15b and 17a joined, counted from the list.
// WP-13c: how long a share is held, and the smallest withdrawal: two less.
// plan-WP-14 14a: the price step reads five (steps, tokens); of the five new ones three are read, and the limiter is read by its name: three less.
// plan-WP-20a: the ceiling of the AI vendors, its budget and the count of its faults are read now; `ai.adapter.*` and the switches of
// the AI (`doctor.*`, `helper.*`, `vault.ocr`) are read by the name that stands in the task (AskAi), so this scan does not see them:
// three less.
// plan-WP-20a: and ai.confidence_bands and ai.usd_to_bdt_rate; all joined, counted from the list.
// plan-WP-19 Default 2: CheckNoShows reads noshow.free_after_doctor_move: one less.
// 17b: the paper, the bells, the report and the list of what nobody opened read four of these and the times of a medicine: five less.
// plan-WP-21: the helper reads its switches, its text and its limits; plan-WP-22: two rate limits, read at run time by name; counted from the list.
// WP-20b: EndOldAiWordsJob reads retention.ai_jobs.days: one less.
// plan-WP-25: the rules of the nightly deletion name five of these: five less.
// plan-WP-19 decision 23: the review of an emergency access and the word to the patient read their two settings: 101 to 99.
// plan-WP-26 part 26h: a call reads ai.indicator and low_data.video_off_by_default: two less. What nothing reads is off the page
// (SettingsWithoutEffect, SettingsOnThePageTest).
// plan-WP-25, 25h: the lists of seals are locked as long as the audit log is kept: one less.
// plan-WP-26, the walks with a real login: rate_limits.birth_date_tries is read at run time by name: one more.
const SETTINGS_NOT_READ_YET_MAX = 86;

const SETTINGS_NOT_READ_YET = [
    'ai.adapter.llm', 'ai.adapter.ocr',
    'ai.adapter.stt_batch', 'ai.adapter.stt_live',
    'ai.live_batch_ms',
    'ai.prompt_min_gap_seconds',
    'api.v1_sunset_days', 'app.min_version', 'app_lock.background_seconds',
    'consult.types', 'doctor.brief',
    'doctor.drafts', 'doctor.live_prompts', 'doctor.live_transcript', 'doctor.voice_note_summary',
    'helper.medicine_explainer',
    'helper.own_condition_to_duty_doctor', 'helper.report_reader', 'helper.triage',
    'notifications.lock_screen_detail',
    'payments.gateway_fee_on_refund',
    'rate_limits.api', 'rate_limits.booking_write', 'rate_limits.exports',
    'rate_limits.hw_lookup', 'rate_limits.media', 'rate_limits.otp_number_day', 'rate_limits.otp_send', 'rate_limits.otp_verify', 'rate_limits.pin_verify',
    'rate_limits.public', 'rate_limits.qr_verify', 'rate_limits.second_step', 'rate_limits.site',
    'rate_limits.site_search', 'rate_limits.site_video', 'rate_limits.two_factor', 'rate_limits.upload',
    'rate_limits.webhooks',
    'retention.access_logs.years', 'retention.accounts.years_after_close',
    'retention.ai_chat.days', 'retention.ai_chat_danger.years',
    'retention.complaints.years', 'retention.consent_records.years_after_close', 'retention.data_rights.years',
    'retention.deletion_logs.years',
    'retention.doctors.years_after_leave', 'retention.finance.years',

    'retention.quality.years',
    'retention.reviews.years', 'retention.stats.years',
    'retention.support.years', 'retention.transcripts.years',
    'support.first_reply_hours',

    'vault.ocr',
    // plan-WP-08 decision 47: new definitions, by CR.
    'rate_limits.invites', 'rate_limits.invite_sms', 'rate_limits.nid_save', 'rate_limits.patient_lookup',
    // plan-WP-18 decision 48: new definitions, by CR.
    'rate_limits.upload_pages', 'rate_limits.vault_files', 'rate_limits.vault_values',
    // plan-WP-11 decision 53: the 15 rows of the Doctors work, read by its later rounds.
    'rate_limits.doctor_registration',
    'payments.fee.min_taka', 'payments.fee.max_taka',
    // plan-WP-12 decision 47: the limiter is read at run time by name. plan-WP-16: so are these five.
    'rate_limits.call_token', 'rate_limits.call_write', 'rate_limits.call_numbers', 'rate_limits.call_code', 'rate_limits.webhook_calls',
    'rate_limits.danger_check',
    // plan-WP-23 decision 25.

    'rate_limits.video_upload', 'rate_limits.video_play', 'rate_limits.video_reports',
    // plan-WP-13 decision 47: read by the groups of 13a (A to E).
    // plan-WP-17 decision 41: read by its groups (A to E).
    'rate_limits.qr_check_number',
    // plan-WP-15 15b.
    'rate_limits.contact', 'rate_limits.support_number', 'rate_limits.support_write',
    // plan-WP-22: read at run time by name, like the others.
    'rate_limits.service_orders', 'rate_limits.partner_actions',
    // plan-WP-19: read at run time by name too.
    'rate_limits.emergency_access',
    // plan-WP-14: earning (14b) reads the first one.
    'rate_limits.coupon_check',
    // plan-WP-26, the walks with a real login: read at run time by name.
    'rate_limits.birth_date_tries',
];

/**
 * The literal setting keys a piece of PHP passes to SettingsService, comments left out.
 *
 * @return list<string>
 */
function settingsReadScan(string $php): array
{
    $code = '';
    foreach (token_get_all($php) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($token) ? $token[1] : $token;
    }

    preg_match_all(
        '/(?:\$settings|\$this->settings|app\(\s*SettingsService::class\s*\))\s*->\s*'
        .'(?:get|fresh|bool|int|string|file|enum|list|json|set|valuesFrom)\(\s*(?:\'([^\'$]+)\'|"([^"$\{]+)")/',
        $code,
        $matches,
    );
    $keys = array_filter([...$matches[1], ...$matches[2]], fn (string $key): bool => $key !== '');

    return array_values(array_unique($keys));
}

/** @return array<string, list<string>> key => files (relative to app/) that read it */
function settingsReadInApp(): array
{
    $reads = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        foreach (settingsReadScan((string) file_get_contents($file->getPathname())) as $key) {
            $reads[$key][] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(app_path()) + 1));
        }
    }
    // The nightly deletion reads the setting that each of its rules names (RetentionNight, plan-WP-25).
    foreach (app(RetentionRules::class)->all() as $rule) {
        $reads[$rule->setting()][] = str_replace(DIRECTORY_SEPARATOR, '/', substr((string) (new ReflectionClass($rule))->getFileName(), strlen(app_path()) + 1));
    }
    ksort($reads);

    return $reads;
}

/** @return list<string> */
function settingsDefinedKeys(): array
{
    return array_column(SettingDefinitionSeeder::catalogue(), 'key');
}

it('finds literal keys passed to SettingsService and ignores comments and other calls (planted code)', function (): void {
    $planted = <<<'PHP'
        <?php
        // $this->settings->int('in.a_comment');
        /** $settings->bool('in.a_docblock') */
        $a = $this->settings->int('files.url_minutes');
        $b = $settings->fresh( 'system.sample_mode', SettingScope::global());
        $c = app(SettingsService::class)->enum("lang.digits");
        $d = $request->get('not.a_setting');
        $e = config('app.min_version');
        $f = $this->settings->json("rate_limits.{$name}");
        PHP;

    expect(settingsReadScan($planted))->toBe(['files.url_minutes', 'system.sample_mode', 'lang.digits']);
});

it('defines every key that code reads', function (): void {
    $undefined = array_diff_key(settingsReadInApp(), array_flip(settingsDefinedKeys()));

    expect($undefined)->toBe([]);
});

it('reads every defined key, apart from the shrinking "not read yet" list', function (): void {
    $read = array_keys(settingsReadInApp());
    $defined = settingsDefinedKeys();

    $unreadAndUnlisted = array_values(array_diff($defined, $read, SETTINGS_NOT_READ_YET));
    $listedButRead = array_values(array_intersect(SETTINGS_NOT_READ_YET, $read));
    $listedButUndefined = array_values(array_diff(SETTINGS_NOT_READ_YET, $defined));

    expect($unreadAndUnlisted)->toBe([], 'defined, never read and not on the list')
        ->and($listedButRead)->toBe([], 'read in code now: remove from SETTINGS_NOT_READ_YET and lower SETTINGS_NOT_READ_YET_MAX')
        ->and($listedButUndefined)->toBe([], 'not a defined key')
        ->and(array_unique(SETTINGS_NOT_READ_YET))->toHaveCount(count(SETTINGS_NOT_READ_YET))
        ->and(count(SETTINGS_NOT_READ_YET))->toBeLessThanOrEqual(SETTINGS_NOT_READ_YET_MAX);
});
