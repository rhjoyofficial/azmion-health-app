<?php

declare(strict_types=1);

use App\Core\Settings\Models\SettingDefinition;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\Surface;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\Gate;
use Tests\Support\FlowsFixtures;

/*
 * plan-WP-09 decision 7: who sees and edits which setting. Every definition of the catalogue is walked for each of the
 * 14 sample logins and compared with the HAND-WRITTEN table below, never with one derived by the policy's own rules
 * (a derived table only proves the code equals itself). The lists are typed out from spec/08 and the permission
 * matrix: ML edits exactly its 40 clinical keys (27 settings.edit_clinical + 13 settings.edit_medical_lead), two of
 * them sensitive, so ML opens the history of 38; CE edits exactly coverage.outside_text; FIN reads the 72 money keys,
 * no history; APR opens every history and sees no value; ADM (who also holds ML in the sample set) sees and edits all;
 * OPS, HW and PU get 403 on AD-32; the patient-side and doctor logins never reach /admin. The catalogue count comes
 * from database/data/settings-catalogue.php, never a typed number.
 */

const VISIBILITY_ML_KEYS = [
    // settings.edit_clinical (27; plan-WP-18 decision 48 adds six alerts.* and vault.values_open; plan-WP-17 decision 41 adds rx.signing_enabled; plan-WP-10 decision 36 adds site.health_note_text)
    'alerts.critical_outcome_minutes', 'alerts.critical_fold_minutes', 'alerts.false_alarm_cooling_minutes', 'alerts.adult_limits_min_age_years',
    'alerts.value_max_age_days', 'alerts.wellness_values_alert', 'vault.values_open',
    'alerts.critical_ack_minutes', 'recordings.default_mode', 'rx.sign_session_max_hours', 'access.emergency_review_days',
    'doctors.approval_checklist', 'helper.general_info', 'helper.doctor_finder', 'helper.own_condition_to_duty_doctor',
    'doctor.brief', 'doctor.live_transcript', 'doctor.drafts', 'doctor.voice_note_summary', 'rx.amend_reason_min_chars',
    'quality.sample_bp', 'retention.health_records.years_after_last_activity', 'retention.ai_chat_danger.years',
    'videos.doctor_needs_approval', 'videos.disclaimer_text', 'site.health_note_text', 'rx.signing_enabled',
    // settings.edit_medical_lead (14; plan-WP-17 decision 41 adds four, plan-WP-21 point 19 helper.rewording)
    'helper.report_reader', 'helper.rewording', 'helper.medicine_explainer', 'helper.triage', 'doctor.live_prompts', 'ai.prompt_min_gap_seconds',
    'ai.confidence_bands', 'ai.helper.rule_text', 'rx.list_a_min_video_seconds', 'quality.review_criteria',
    'rx.weight_below_age', 'rx.pregnancy_from_age', 'rx.pregnancy_to_age', 'rx.ask_above_units',
];

/** The two sensitive keys ML edits: ML sees and edits them, but does not open their history. */
const VISIBILITY_ML_SENSITIVE = ['rx.sign_session_max_hours', 'access.emergency_review_days'];

const VISIBILITY_CE_KEYS = ['coverage.outside_text'];

/** spec/08 section 0 money settings (step_up_class money): FIN reads them (spec/05 M11 "FIN (read money keys)"). */
const VISIBILITY_MONEY_KEYS = [
    'payments.money_model', 'payments.platform_fee_bp', 'services.commission_bp', 'services.free_cancel_until', 'doctor_chat.fee_taka', 'money.two_person_threshold_taka',
    'payments.sslcommerz_ipn_ips', 'payments.discount_borne_by', 'payments.gateway_fee_on_refund',
    'refunds.patient_cancel_full_hours', 'refunds.patient_cancel_late_bp', 'refunds.doctor_no_show_bp',
    'refunds.not_enough_service_bp', 'refunds.instant_queue_timeout_bp', 'refunds.queue_leave_bp', 'refunds.queue_leave_after_doctor_bp', 'refunds.destination',
    'calls.enough_minutes',
    'noshow.patient_grace_minutes', 'noshow.doctor_grace_minutes', 'noshow.doctor_busy_extra_minutes', 'noshow.patient_fee_kept_bp', 'booking.reschedule_min_hours',
    // plan-WP-19 decision 18.
    'noshow.free_after_doctor_move',
    'queue.instant.max_wait_minutes', 'followup.report_window_days', 'fraud.rewards_per_device_days',
    'shifts.rate.instant_gp_hour_taka', 'shifts.rate.speciality_hour_taka', 'shifts.rate.chat_review_hour_taka',
    'payouts.schedule', 'payouts.run_weekday', 'payouts.min_withdrawal_taka', 'payouts.earnings_hold_days',
    'payouts.bank_change_cooloff_hours', 'ai.daily_budget_usd_micros', 'ai.usd_to_bdt_rate', 'tokens.per_taka',
    'tokens.default_earn_per_taka', 'tokens.expiry_days', 'tokens.max_redeem_bp', 'invite.reward_tokens',
    'invite.reward_tokens_new_user', 'perks.enabled', 'loyalty.enabled', 'loyalty.window_days', 'loyalty.stack_with_perk',
    'dues.allowed', 'dues.max_open_taka',
    // plan-WP-11 decision 28: the bounds of every consultation fee.
    'payments.fee.min_taka', 'payments.fee.max_taka',
    // plan-WP-15 decision 41: what we spend on SMS.
    'notifications.sms_by_notice', 'sms.daily_parts',
    // plan-WP-13 decision 47: eleven, "as every money setting".
    'payments.enabled', 'payments.min_minutes_left', 'payments.check_plan', 'payments.unknown_after_minutes', 'payments.held_hours',
    'payments.nightly_check_limit', 'refunds.retry_count', 'refunds.signal_count', 'refunds.send_after_minutes', 'refunds.on_its_way_days', 'documents.issuer',
    'reconciliation.red_after_days',
    // plan-WP-14: what we give away, and when finance looks at it.
    'invite.enabled', 'invite.max_rewards', 'invite.reward_window_days',
    'coupons.enabled', 'tokens.max_earn_bp', 'tokens.returned_min_days', 'perks.doctor_signal',
];

/** What no code reads yet stands on no page for anybody, whatever rights they hold (plan-WP-26 decision 4). */
const VISIBILITY_OFF_THE_PAGE = [
    'consult.types', 'payments.gateway_fee_on_refund', 'support.first_reply_hours', 'notifications.lock_screen_detail', 'api.v1_sunset_days',
    'doctor.live_transcript', 'doctor.live_prompts', 'ai.prompt_min_gap_seconds', 'ai.live_batch_ms', 'ai.adapter.stt_live', 'ai.adapter.ocr', 'vault.ocr',
];

/** The 14 sample logins: roles held (ADM also holds ML, CR-02) and the surface each signs in on. */
const VISIBILITY_LOGINS = [
    'PAT' => [['PAT'], 'patient_web'], 'FAD' => [['FAD'], 'patient_web'], 'CG' => [['CG'], 'patient_web'],
    'DOC' => [['DOC'], 'console'], 'DUT' => [['DUT'], 'console'], 'SUP' => [['SUP'], 'console'],
    'HW' => [['HW'], 'admin'], 'PU' => [['PU'], 'admin'], 'OPS' => [['OPS'], 'admin'], 'FIN' => [['FIN'], 'admin'],
    'CE' => [['CE'], 'admin'], 'ML' => [['ML'], 'admin'], 'ADM' => [['ADM', 'ML'], 'admin'], 'APR' => [['APR'], 'admin'],
];

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->seed(PermissionCatalogueSeeder::class);
});

/** @param  list<string>  $roles */
function visibilityLogin(array $roles): User
{
    $kind = match ($roles[0]) {
        'PAT', 'FAD', 'CG' => 'patient', 'DOC', 'DUT', 'SUP' => 'doctor', 'PU' => 'partner', default => 'staff',
    };
    $user = User::factory()->kind($kind)->create();
    foreach ($roles as $code) {
        UserRole::factory()->code($code)->create(['user_id' => $user->id]);
    }

    return $user;
}

/**
 * The hand-written expectation for one login and one key: [sees the value, edits, opens the history, is listed].
 *
 * @return array{0: bool, 1: bool, 2: bool, 3: bool}
 */
function visibilityExpected(string $login, string $key): array
{
    if (in_array($key, VISIBILITY_OFF_THE_PAGE, true)) {
        return [false, false, false, false];
    }
    $ml = in_array($key, VISIBILITY_ML_KEYS, true);
    $mlHistory = $ml && ! in_array($key, VISIBILITY_ML_SENSITIVE, true);
    $ce = in_array($key, VISIBILITY_CE_KEYS, true);
    $money = in_array($key, VISIBILITY_MONEY_KEYS, true);

    return match ($login) {
        'ADM' => [true, true, true, true],
        'ML' => [$ml, $ml, $mlHistory, $ml],
        'CE' => [$ce, $ce, $ce, $ce],
        'FIN' => [$money, false, false, $money],
        'APR' => [false, false, true, true],
        default => [false, false, false, false],
    };
}

it('holds the hand-written lists to the counts of decision 7 and to the catalogue file', function (): void {
    $catalogue = array_column(require database_path('data/settings-catalogue.php'), 'key');

    expect(VISIBILITY_ML_KEYS)->toHaveCount(41)
        ->and(array_unique(VISIBILITY_ML_KEYS))->toHaveCount(41)
        ->and(VISIBILITY_MONEY_KEYS)->toHaveCount(72)
        ->and(array_unique(VISIBILITY_MONEY_KEYS))->toHaveCount(72)
        ->and(array_diff([...VISIBILITY_ML_KEYS, ...VISIBILITY_MONEY_KEYS, ...VISIBILITY_CE_KEYS], $catalogue))->toBe([])
        ->and(SettingDefinition::query()->count())->toBe(count($catalogue))
        ->and($catalogue)->toContain('rate_limits.media', 'rate_limits.site', 'rate_limits.site_search', 'rate_limits.site_video')
        // plan-WP-08 decision 47 (plan-WP-09 Interfaces 17): the ten account settings of WP-08, and the one of CR-28.
        ->and($catalogue)->toContain('accounts.invite_valid_days', 'caregiver.link_end_presets_days',
            'data_rights.export_link_hours', 'data_rights.export_max_downloads', 'rate_limits.invites',
            'rate_limits.invite_sms', 'rate_limits.nid_save', 'rate_limits.patient_lookup',
            'accounts.patient_lookup_daily_alert', 'accounts.dependant_restore_days', 'data_rights.deletion_wait_days',
            'accounts.own_account_wait_days')
        // plan-WP-18 decision 48: the six settings of the vault.
        ->and($catalogue)->toContain('vault.item_max_pages', 'vault.pdf_original_max_mb', 'vault.share_max_items',
            'vault.share_custom_max_hours', 'rate_limits.upload_pages', 'rate_limits.vault_files', 'rate_limits.vault_values')
        // Review of the uploads, finding 2: the two ceilings of a vault.
        ->and($catalogue)->toContain('vault.max_open_uploads', 'vault.max_stored_mb');
});

it('answers every definition for every sample login exactly as the hand-written table says', function (string $login): void {
    [$roles] = VISIBILITY_LOGINS[$login];
    $user = visibilityLogin($roles);
    $policy = app(SettingDefinitionPolicy::class);
    $gate = Gate::forUser($user);

    $wrong = [];
    $counts = ['value' => 0, 'edit' => 0, 'history' => 0, 'listed' => 0];
    foreach (SettingDefinition::query()->orderBy('key')->get() as $definition) {
        $expected = visibilityExpected($login, $definition->key);
        $actual = [
            $policy->canSeeValue($user, $definition),
            $policy->canEdit($user, $definition),
            $policy->canSeeHistory($user, $definition),
            $policy->isListed($user, $definition),
        ];
        $abilities = [$gate->allows('view', $definition), $gate->allows('update', $definition), $gate->allows('history', $definition)];
        if ($actual !== $expected || $abilities !== array_slice($expected, 0, 3)) {
            $wrong[] = $definition->key.': expected '.json_encode($expected).', got '.json_encode($actual).' abilities '.json_encode($abilities);
        }
        $counts['value'] += (int) $actual[0];
        $counts['edit'] += (int) $actual[1];
        $counts['history'] += (int) $actual[2];
        $counts['listed'] += (int) $actual[3];
    }

    $all = SettingDefinition::query()->count() - count(VISIBILITY_OFF_THE_PAGE);
    $expectedCounts = match ($login) {
        'ADM' => ['value' => $all, 'edit' => $all, 'history' => $all, 'listed' => $all],
        'ML' => ['value' => 38, 'edit' => 38, 'history' => 36, 'listed' => 38],
        'CE' => ['value' => 1, 'edit' => 1, 'history' => 1, 'listed' => 1],
        'FIN' => ['value' => 71, 'edit' => 0, 'history' => 0, 'listed' => 71],
        'APR' => ['value' => 0, 'edit' => 0, 'history' => $all, 'listed' => $all],
        default => ['value' => 0, 'edit' => 0, 'history' => 0, 'listed' => 0],
    };
    // The counts per login are asserted here, so the passing run is the count pasted in verify-WP-09.md.
    expect($wrong)->toBe([])
        ->and($counts)->toBe($expectedCounts);
})->with(array_keys(VISIBILITY_LOGINS));

/** @return array<string, mixed> the Inertia props of a GET */
function visibilityInertia(mixed $test, string $url): array
{
    $response = $test->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->get($url);
    $response->assertOk();

    return $response->json('props');
}

it('lists on AD-32 exactly what the table lets each settings reader see, with the right flags', function (string $login): void {
    [$roles] = VISIBILITY_LOGINS[$login];
    $user = visibilityLogin($roles);
    $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Admin));

    $rows = [];
    $page = 1;
    do {
        $props = visibilityInertia($this, "/admin/settings?limit=100&page={$page}");
        foreach ($props['settings']['data'] as $row) {
            $rows[$row['key']] = $row;
        }
        $page++;
    } while ($props['settings']['links']['next'] !== null);

    $expectedKeys = array_values(array_filter(
        array_column(require database_path('data/settings-catalogue.php'), 'key'),
        fn (string $key): bool => visibilityExpected($login, $key)[3],
    ));
    $wrong = [];
    foreach ($rows as $key => $row) {
        [$value, $edit, $history] = visibilityExpected($login, $key);
        if ([$row['canSeeValue'], $row['canEdit'], $row['canSeeHistory']] !== [$value, $edit, $history]
            || (! $value && $row['value'] !== null)) {
            $wrong[] = $key;
        }
    }

    expect(array_keys($rows))->toEqualCanonicalizing($expectedKeys)
        ->and($wrong)->toBe([]);
})->with(['ADM', 'ML', 'CE', 'FIN', 'APR']);

it('answers 403 on AD-32 to OPS, HW and PU, who hold no settings key', function (string $login): void {
    [$roles] = VISIBILITY_LOGINS[$login];
    $user = visibilityLogin($roles);

    $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Admin))
        ->get('/admin/settings')->assertForbidden();
})->with(['OPS', 'HW', 'PU']);

it('never lets a patient-side or doctor login reach /admin/settings', function (string $login): void {
    [$roles, $surface] = VISIBILITY_LOGINS[$login];
    $user = visibilityLogin($roles);

    $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::from($surface)))
        ->getJson('/admin/settings')->assertForbidden();
})->with(['PAT', 'FAD', 'CG', 'DOC', 'DUT', 'SUP']);

it('answers 404 for a key the login may not see at all, and 403 where it is listed without that right', function (): void {
    $fin = visibilityLogin(['FIN']);
    $this->actingAs($fin)->withSession(FlowsFixtures::webSession($fin, Surface::Admin));
    $this->get('/admin/settings/pin.max_attempts')->assertNotFound();
    $this->get('/admin/settings/payments.platform_fee_bp/history')->assertForbidden();

    $apr = visibilityLogin(['APR']);
    $this->actingAs($apr)->withSession(FlowsFixtures::webSession($apr, Surface::Admin));
    $this->get('/admin/settings/pin.max_attempts')->assertForbidden();
    visibilityInertia($this, '/admin/settings/pin.max_attempts/history');

    $ml = visibilityLogin(['ML']);
    $this->actingAs($ml)->withSession(FlowsFixtures::webSession($ml, Surface::Admin));
    visibilityInertia($this, '/admin/settings/quality.sample_bp/history');
    $this->get('/admin/settings/rx.sign_session_max_hours/history')->assertForbidden();
    $this->get('/admin/settings/payments.platform_fee_bp')->assertNotFound();
});
