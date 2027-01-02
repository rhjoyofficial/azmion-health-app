<?php

declare(strict_types=1);

use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Settings\Checks\BilingualTextFilled;
use App\Core\Settings\Checks\BrandColoursPassContrast;
use App\Core\Settings\Checks\BrandColourTokenFormat;
use App\Core\Settings\Checks\BrandLogoFile;
use App\Core\Settings\Checks\BrandNameBnLength;
use App\Core\Settings\Checks\ClockTimes;
use App\Core\Settings\Checks\ConfidenceBandsOrdered;
use App\Core\Settings\Checks\ConsultWindowCoversFollowUp;
use App\Core\Settings\Checks\DeviceAccountsCoverFamily;
use App\Core\Settings\Checks\DoctorSignalNumbers;
use App\Core\Settings\Checks\DocumentIssuer;
use App\Core\Settings\Checks\DocumentNumberPrefixes;
use App\Core\Settings\Checks\IpOrCidrList;
use App\Core\Settings\Checks\LooksKeptAsLongAsTheRecord;
use App\Core\Settings\Checks\MobileIdleWithinMaxDays;
use App\Core\Settings\Checks\PaymentCheckPlan;
use App\Core\Settings\Checks\PhoneFormat;
use App\Core\Settings\Checks\QueueWaitAllowsThreeOffers;
use App\Core\Settings\Checks\RateLimitShape;
use App\Core\Settings\Checks\RealPatientsNeedEveryEraser;
use App\Core\Settings\Checks\RecordingFloorBelowVideoFloor;
use App\Core\Settings\Checks\ReplayBelowRecordingRetention;
use App\Core\Settings\Checks\RxCheckAddress;
use App\Core\Settings\Checks\SampleModeNeedsPublishedRules;
use App\Core\Settings\Checks\SemanticVersions;
use App\Core\Settings\Checks\SmsAmounts;
use App\Core\Settings\Checks\SmsByNotice;
use App\Core\Settings\Checks\TriageOnWhileHelpersOn;
use App\Core\Settings\Checks\UploadTargetBelowOriginal;
use App\Core\Settings\Checks\VideoRetentionWithinRecordings;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Settings\DeletionWaitWithinSecurityLog;
use App\Modules\Accounts\Settings\ExportLinkWithinRetention;
use App\Modules\AI\Settings\AdapterIsActiveVendor;
use App\Modules\AI\Settings\VendorModeIsTheCeiling;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Settings\FeeRangeInOrder;
use App\Modules\Doctors\Settings\ReapplyWithinRetention;
use App\Modules\Doctors\Settings\SlotsCoverBookingDays;
use App\Modules\Education\Settings\LowDataBelowStandard;
use App\Modules\Education\Settings\VersionsFitTheFolder;
use App\Modules\Perks\Models\BionicLink;
use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Settings\RxNumbers;
use App\Modules\Services\Settings\AnswerHoursInOrder;
use App\Modules\Services\Settings\ReportsWaitForAlarms;
use App\Modules\Services\Settings\VisitWindows;
use App\Modules\Vault\Settings\FoldWithinAcknowledge;
use App\Modules\Vault\Settings\ShareCustomMaxCoversPresets;
use App\Modules\Vault\Settings\UploadTargetReadable;
use App\Modules\Vault\Settings\ValuesOpenNeedsSms;
use App\Modules\Web\Settings\StoreAddress;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;
use Tests\Support\ScopeTargetFixtures;

/*
 * The save checks of spec/08 section 4 and the value-format rules of single rows (plan-WP-05 decision 18, R9, R11):
 * each check refuses one save and allows one, through SettingsService::set(), which runs every registered check inside
 * the write transaction. R11: a check sees the other key at every scope and every value scheduled after the save.
 */

const CROSS_CHECK_DOCTOR = '0193b3a0-7c4e-7a1b-9c3d-00000000c0d1';

const CROSS_CHECK_SPECIALITY = '0193b3a0-7c4e-7a1b-9c3d-00000000c5e1';

/** Seeds the three ai_vendors rows (plan-WP-05 decision 21); a string, because the class arrives after this file. */
const CROSS_CHECK_AI_VENDOR_SEEDER = 'Database\\Seeders\\Core\\AiVendorSeeder';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    // plan-WP-09 decision 6: an override names a real target.
    ScopeTargetFixtures::make(doctors: [CROSS_CHECK_DOCTOR], specialities: [CROSS_CHECK_SPECIALITY]);
    $this->actingAs(User::factory()->create());
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
    $this->settings = app(SettingsService::class);
});

/** Save as an admin would (global scope unless given); the reason is not under test. */
function crossCheckSave(string $key, mixed $value, ?SettingScope $scope = null, ?string $from = null): void
{
    app(SettingsService::class)->set($key, $value, $scope ?? SettingScope::global(), 'test', $from === null ? null : CarbonImmutable::parse($from));
}

/** A shorter retention needs a second person (plan-WP-25, RetentionSecondPersonTest); here the other checks are under test, so the system saves it. */
function crossCheckShorter(string $key, int $value): void
{
    app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'test');
}

function crossCheckRefused(string $key, mixed $value, string $message, ?SettingScope $scope = null, ?string $from = null): void
{
    expect(fn () => crossCheckSave($key, $value, $scope, $from))->toThrow(InvalidSettingValue::class, $message);
}

it('registers the spec/08 section 4 checks and the format checks in the Core provider, then the AI and Education ones', function (): void {
    $registered = array_map(fn (object $check): string => $check::class, iterator_to_array(app()->tagged(SettingsService::CROSS_CHECKS)));

    expect($registered)->toBe([
        ReplayBelowRecordingRetention::class, VideoRetentionWithinRecordings::class,
        // plan-WP-25 decision 7: who looked is known as long as the record needs it.
        LooksKeptAsLongAsTheRecord::class,
        // plan-WP-16 decision 25: recordings stop later than films.
        RecordingFloorBelowVideoFloor::class, ConsultWindowCoversFollowUp::class,
        QueueWaitAllowsThreeOffers::class, UploadTargetBelowOriginal::class, MobileIdleWithinMaxDays::class,
        DeviceAccountsCoverFamily::class, TriageOnWhileHelpersOn::class, SampleModeNeedsPublishedRules::class,
        // plan-WP-26 part 9: no data of real people where nobody has built the way to delete it.
        RealPatientsNeedEveryEraser::class,
        BrandColourTokenFormat::class, BrandColoursPassContrast::class, BrandNameBnLength::class, PhoneFormat::class,
        BilingualTextFilled::class, IpOrCidrList::class, ClockTimes::class, AlarmPhones::class, SemanticVersions::class,
        DocumentNumberPrefixes::class, RxCheckAddress::class, DocumentIssuer::class, PaymentCheckPlan::class, DoctorSignalNumbers::class, ConfidenceBandsOrdered::class, RateLimitShape::class,
        // plan-WP-15 decision 41: which notices go as SMS, and how many parts and messages.
        SmsByNotice::class, SmsAmounts::class,
        // AccountsServiceProvider (plan-WP-08 decision 47), then AIServiceProvider and EducationServiceProvider, after
        // the Core provider (bootstrap/providers.php).
        ExportLinkWithinRetention::class, DeletionWaitWithinSecurityLog::class, AdapterIsActiveVendor::class, VendorModeIsTheCeiling::class, LowDataBelowStandard::class,
        VersionsFitTheFolder::class,
        // AdminServiceProvider: brand.logo_file names a live uploaded logo (plan-WP-09 decision 25).
        BrandLogoFile::class,
        // DoctorsServiceProvider: the fee range, the days free times are made ahead (plan-WP-11 decision 53) and the wait
        // after a rejection (R7 (5)).
        FeeRangeInOrder::class, SlotsCoverBookingDays::class, ReapplyWithinRetention::class,
        // PrescriptionsServiceProvider (plan-WP-17 decision 41).
        RxNumbers::class,
        // ServicesServiceProvider (plan-WP-22): the parts of the day of a visit, and reports only when an alarm is heard.
        VisitWindows::class, ReportsWaitForAlarms::class, AnswerHoursInOrder::class,
        // VaultServiceProvider (plan-WP-18 decisions 28 and 48).
        ShareCustomMaxCoversPresets::class, UploadTargetReadable::class, FoldWithinAcknowledge::class, ValuesOpenNeedsSms::class,
        // WebServiceProvider: the store addresses of the app are links to the two stores (plan-WP-10 decision 36).
        StoreAddress::class,
    ]);
});

it('keeps the key lists of the checks equal to the catalogue (a new helper, limiter or adapter key must join)', function (): void {
    $keys = array_column(SettingDefinitionSeeder::catalogue(), 'key');
    $starting = fn (string $prefix): array => array_values(array_filter($keys, fn (string $key): bool => str_starts_with($key, $prefix)));
    $helpers = array_values(array_diff($starting('helper.'), [TriageOnWhileHelpersOn::TRIAGE]));
    $limiters = $starting('rate_limits.');
    $adapters = $starting('ai.adapter.');
    $want = fn (array $list): array => (function () use ($list): array {
        sort($list);

        return $list;
    })();

    expect($want(TriageOnWhileHelpersOn::HELPERS))->toBe($want($helpers))
        ->and($want((new RateLimitShape)->keys()))->toBe($want($limiters))
        ->and($want((new AdapterIsActiveVendor)->keys()))->toBe($want($adapters));
});

// plan-WP-08 decision 51: whether the last notice of a deletion still counts is read from the security log (a number changed, a
// login locked), and the wait of 60 days is longer than the shortest log an admin may choose (30 days).
it('keeps the security log at least as long as an accepted deletion waits, from either side', function (): void {
    crossCheckRefused('retention.auth_events.days', 59, 'would delete the security log (59 days) before an accepted deletion ends (60 days)');
    crossCheckShorter('retention.auth_events.days', 60);
    crossCheckRefused('data_rights.deletion_wait_days', 61, 'would delete the security log (60 days) before an accepted deletion ends (61 days)');
    crossCheckSave('data_rights.deletion_wait_days', 30);
    crossCheckShorter('retention.auth_events.days', 30);

    expect($this->settings->int('retention.auth_events.days'))->toBe(30);
});

// Check 1. The ranges keep it true today (replay at most 30 days, retention at least 1 year); it stays so a later
// range change cannot open the hole, and is proven on the check itself.
it('refuses replay days not shorter than the recording retention (check 1)', function (): void {
    $check = new ReplayBelowRecordingRetention;
    $now = $this->clock->now();

    expect($check->problem('recordings.patient_replay_days', 1825, SettingScope::global(), $now, $this->settings))
        ->toBe('would let patients replay for 1825 days, not shorter than the recording retention (5 years = 1825 days)')
        ->and($check->problem('recordings.patient_replay_days', 1824, SettingScope::global(), $now, $this->settings))->toBeNull();

    // Through a save: the shortest retention (1 year) still leaves the longest replay (30 days) below it.
    crossCheckShorter('retention.recordings_video.years', 1);
    crossCheckShorter('retention.recordings.years', 1);
    crossCheckSave('recordings.patient_replay_days', 30);

    expect($this->settings->int('recordings.patient_replay_days'))->toBe(30);
});

it('refuses call video kept longer than call audio, from either side (check 2)', function (): void {
    crossCheckRefused('retention.recordings_video.years', 6, 'would keep call video (6 years) longer than call audio (5 years)');
    crossCheckSave('retention.recordings_video.years', 5);
    crossCheckRefused('retention.recordings.years', 4, 'would keep call video (5 years) longer than call audio (4 years)');
    crossCheckSave('retention.recordings.years', 6);

    expect($this->settings->int('retention.recordings.years'))->toBe(6);
});

it('refuses a record access window shorter than the follow-up window, at every scope (check 3, R11)', function (): void {
    crossCheckRefused('access.consult_window_days', 10, 'shorter than the free follow-up window (14 days)');

    // A doctor's own follow-up window counts against the global access window, both ways.
    crossCheckRefused('followup.report_window_days', 20, 'record access window (14 days) shorter than the free follow-up window (20 days)',
        SettingScope::doctor(CROSS_CHECK_DOCTOR));
    crossCheckSave('access.consult_window_days', 30);
    crossCheckSave('followup.report_window_days', 20, SettingScope::doctor(CROSS_CHECK_DOCTOR));
    crossCheckRefused('access.consult_window_days', 15, '(against followup.report_window_days at doctor '.CROSS_CHECK_DOCTOR.')');
    crossCheckSave('access.consult_window_days', 20);

    expect($this->settings->int('access.consult_window_days'))->toBe(20);
});

it('refuses a value that breaks the rule with a value scheduled for later (R11)', function (): void {
    crossCheckSave('access.consult_window_days', 30);
    crossCheckSave('followup.report_window_days', 20, SettingScope::speciality(CROSS_CHECK_SPECIALITY), '2027-02-01 00:00:00');

    // Today the speciality still has the default 14, but from February it has 20: an access window of 15 would break it.
    crossCheckRefused('access.consult_window_days', 15,
        '(against followup.report_window_days at speciality '.CROSS_CHECK_SPECIALITY.', from 2027-02-01T00:00:00Z)');
    crossCheckSave('followup.report_window_days', 12, SettingScope::speciality(CROSS_CHECK_SPECIALITY), '2027-03-01 00:00:00');
    crossCheckRefused('access.consult_window_days', 15, 'from 2027-02-01T00:00:00Z');
    // Saved from March 2, the value meets what is in force then (12 for the speciality, 14 global): allowed.
    crossCheckSave('access.consult_window_days', 15, from: '2027-03-02 00:00:00');
    crossCheckSave('access.consult_window_days', 20);

    expect($this->settings->int('access.consult_window_days'))->toBe(20);
});

it('refuses an instant queue wait shorter than three accept turns (check 4)', function (): void {
    crossCheckSave('queue.instant.max_wait_minutes', 5);
    crossCheckRefused('queue.instant.accept_seconds', 120, 'would let the instant queue wait (5 min = 300 s) end before 3 doctors were offered the patient (120 s each = 360 s)');
    crossCheckSave('queue.instant.accept_seconds', 100);
    crossCheckRefused('queue.instant.accept_seconds', 120, 'end before 3 doctors', from: '2027-02-01 00:00:00');
    crossCheckSave('queue.instant.max_wait_minutes', 6, from: '2027-02-01 00:00:00');
    crossCheckSave('queue.instant.accept_seconds', 120, from: '2027-02-01 00:00:00');
    crossCheckRefused('queue.instant.max_wait_minutes', 5, '(against queue.instant.accept_seconds at global, from 2027-02-01T00:00:00Z)');

    expect($this->settings->int('queue.instant.accept_seconds'))->toBe(100);
});

it('refuses a mobile idle limit above the longest sign-in of the same app (check 6)', function (): void {
    crossCheckRefused('sessions.mobile_idle_days', ['patient' => 100, 'doctor' => 7], 'would let a patient app stay signed in idle (100 days) longer than its longest sign-in (90 days)');
    crossCheckSave('sessions.mobile_idle_days', ['patient' => 90, 'doctor' => 7]);
    crossCheckRefused('sessions.mobile_max_days', ['patient' => 90, 'doctor' => 5], 'doctor app stay signed in idle (7 days) longer than its longest sign-in (5 days)');
    crossCheckSave('sessions.mobile_max_days', ['patient' => 120, 'doctor' => 7]);

    expect($this->settings->json('sessions.mobile_max_days'))->toEqual(['patient' => 120, 'doctor' => 7]);
});

it('refuses fewer accounts per device than the family size (check 7)', function (): void {
    crossCheckRefused('family.max_members', 10, 'would flag a full family on one phone as fraud (8 accounts per device, below the family size 10)');
    crossCheckRefused('fraud.max_accounts_per_device', 7, '(7 accounts per device, below the family size 8)');
    crossCheckSave('fraud.max_accounts_per_device', 12);
    crossCheckSave('family.max_members', 10);

    expect($this->settings->int('family.max_members'))->toBe(10);
});

it('keeps triage on while any other helper is on, now or scheduled (check 8)', function (): void {
    crossCheckRefused('helper.triage', false, 'cannot be off while helper.general_info is on');
    foreach (['helper.general_info', 'helper.doctor_finder', 'helper.own_condition_to_duty_doctor', 'helper.medicine_explainer'] as $helper) {
        crossCheckSave($helper, false);
    }
    crossCheckSave('helper.doctor_finder', true, from: '2027-02-01 00:00:00');
    crossCheckRefused('helper.triage', false, 'cannot be off while helper.doctor_finder is on (against helper.doctor_finder at global, from 2027-02-01T00:00:00Z)');
    crossCheckSave('helper.doctor_finder', false, from: '2027-01-20 00:00:00');
    crossCheckSave('helper.doctor_finder', false, from: '2027-03-01 00:00:00');
    crossCheckRefused('helper.triage', false, 'helper.doctor_finder');

    // With every helper off for good, triage may go off; then no helper may come back on.
    crossCheckSave('helper.triage', false, from: '2027-03-02 00:00:00');
    crossCheckRefused('helper.report_reader', true, 'cannot be on while helper.triage is off (against helper.triage at global, from 2027-03-02T00:00:00Z)');
    crossCheckSave('helper.report_reader', false);
    crossCheckRefused('helper.rewording', true, 'cannot be on while helper.triage is off');

    expect($this->settings->bool('helper.triage'))->toBeTrue();
});

it('refuses sample mode off while a sample doctor is bookable (check 11, R9)', function (): void {
    $doctor = Doctor::factory()->create(['is_sample' => true, 'is_bookable' => true]);

    crossCheckRefused('system.sample_mode', false, 'cannot be switched off while 1 sample doctor(s) are bookable');

    DB::table('doctors')->where('id', $doctor->id)->update(['is_bookable' => false]);
    crossCheckSave('system.sample_mode', false);

    expect($this->settings->bool('system.sample_mode'))->toBeFalse();
});

it('refuses sample mode off while a table without an eraser holds a row (plan-WP-26 part 9)', function (): void {
    $link = BionicLink::factory()->create();

    crossCheckRefused('system.sample_mode', false, 'cannot be switched off while these tables hold rows that nothing could delete for a person: bionic_links');

    $link->newQuery()->whereKey($link->getKey())->delete();
    crossCheckSave('system.sample_mode', false);

    expect($this->settings->bool('system.sample_mode'))->toBeFalse();
});

it('checks the brand colour token names and #RRGGBB values', function (): void {
    crossCheckRefused('brand.colour_tokens', ['accent' => '#000000'], 'has the unknown token accent; tokens: ai, danger, on_primary, perk, primary, surface, text');
    crossCheckRefused('brand.colour_tokens', ['primary' => '#0E7C7'], 'primary must be a #RRGGBB colour');
    crossCheckRefused('brand.colour_tokens', ['#0E7C74'], 'must be an object of colour tokens');
    crossCheckSave('brand.colour_tokens', ['primary' => '#0A5F59']); // a partial object: the rest fall back to design values

    expect($this->settings->json('brand.colour_tokens'))->toBe(['primary' => '#0A5F59']);
});

it('checks the Bangla brand name: empty, or 2 to 40 characters', function (): void {
    crossCheckRefused('brand.name_bn', 'দ', 'must be empty, or 2 to 40 characters long');
    crossCheckRefused('brand.name_bn', '   ', 'must be empty or a real name, not only spaces');
    crossCheckSave('brand.name_bn', '');
    crossCheckSave('brand.name_bn', 'দরদী');

    expect($this->settings->string('brand.name_bn'))->toBe('দরদী');
});

it('checks the support phone format', function (string $value, bool $ok): void {
    if ($ok) {
        crossCheckSave('brand.support_phone', $value);
        expect($this->settings->string('brand.support_phone'))->toBe($value);
    } else {
        crossCheckRefused('brand.support_phone', $value, 'must be a phone number');
    }
})->with([
    'hotline' => ['09600-123456', true],
    'mobile with country code' => ['+880 1711-000000', true],
    'short code' => ['16263', true],
    'sample marked' => ['Sample 09600-000000', true],
    'words' => ['call us', false],
    'double hyphen' => ['09600--123456', false],
    'too short' => ['99', false],
    'too long' => ['+8801711000000000', false],
]);

it('checks both languages are filled on the bilingual texts', function (string $key): void {
    crossCheckRefused($key, ['bn' => ' ', 'en' => 'Filled'], 'needs the bn text filled (both languages)');
    crossCheckRefused($key, ['bn' => 'ভরা', 'en' => 'Filled', 'ar' => 'x'], 'holds ar; only bn and en');
    crossCheckSave($key, ['bn' => 'ভরা', 'en' => 'Filled']);

    expect($this->settings->json($key))->toEqual(['bn' => 'ভরা', 'en' => 'Filled']);
})->with(['coverage.outside_text', 'ai.helper.rule_text', 'videos.disclaimer_text', 'site.health_note_text']);

it('checks the gateway addresses are IPv4 or CIDR', function (): void {
    crossCheckRefused('payments.sslcommerz_ipn_ips', ['103.26.139.0/33'], 'may hold only IPv4 addresses or CIDR blocks, not 103.26.139.0/33');
    crossCheckRefused('payments.sslcommerz_ipn_ips', ['::1'], 'not ::1');
    crossCheckRefused('payments.sslcommerz_ipn_ips', ['103.26.139.300'], 'not 103.26.139.300');
    crossCheckSave('payments.sslcommerz_ipn_ips', ['103.26.139.87', '103.26.139.0/24']);

    expect($this->settings->list('payments.sslcommerz_ipn_ips'))->toBe(['103.26.139.87', '103.26.139.0/24']);
});

it('checks HH:MM times in the reminder list and the quiet hours pair', function (): void {
    crossCheckRefused('reminders.medicine_default_times', ['08:00', '24:00'], 'must be a time as HH:MM (00:00 to 23:59)');
    crossCheckRefused('reminders.medicine_default_times', ['8:00'], 'must be a time as HH:MM');
    crossCheckRefused('notifications.quiet_hours', ['from' => '23:00', 'to' => '7:00'], 'to must be a time as HH:MM');
    crossCheckRefused('notifications.quiet_hours', ['from' => '23:00', 'to' => '07:00', 'days' => 'all'], 'may hold only from and to');
    crossCheckRefused('reminders.medicine_default_times', ['07:30', '21:59'], 'must hold at least three times: morning, noon and night');
    crossCheckRefused('reminders.medicine_default_times', ['07:30', '07:30', '21:59'], 'must not repeat an item');
    crossCheckSave('reminders.medicine_default_times', ['07:30', '13:00', '21:59']);
    crossCheckSave('notifications.quiet_hours', ['from' => '22:00', 'to' => '06:30']);

    expect($this->settings->json('notifications.quiet_hours'))->toEqual(['from' => '22:00', 'to' => '06:30']);
});

it('checks the minimum app versions are semantic versions per app and platform', function (array $value, string $message): void {
    crossCheckRefused('app.min_version', $value, $message);
})->with([
    'two parts' => [['patient' => ['android' => '1.0', 'ios' => '0.1.0'], 'doctor' => ['android' => '0.1.0', 'ios' => '0.1.0']], 'patient.android must be a version like 1.2.3'],
    'leading zero' => [['patient' => ['android' => '01.0.0', 'ios' => '0.1.0'], 'doctor' => ['android' => '0.1.0', 'ios' => '0.1.0']], 'patient.android must be a version'],
    'missing platform' => [['patient' => ['android' => '1.0.0'], 'doctor' => ['android' => '0.1.0', 'ios' => '0.1.0']], 'patient must name exactly the platforms android and ios'],
    'unknown platform' => [['patient' => ['android' => '1.0.0', 'ios' => '1.0.0', 'web' => '1.0.0'], 'doctor' => ['android' => '0.1.0', 'ios' => '0.1.0']], 'patient must name exactly'],
    'unknown app' => [['patient' => ['android' => '1.0.0', 'ios' => '1.0.0'], 'doctor' => ['android' => '0.1.0', 'ios' => '0.1.0'], 'kiosk' => ['android' => '1.0.0', 'ios' => '1.0.0']], 'holds the unknown app kiosk'],
]);

it('allows good minimum app versions', function (): void {
    $value = ['patient' => ['android' => '1.4.0', 'ios' => '1.10.2'], 'doctor' => ['android' => '0.1.0', 'ios' => '0.1.0']];
    crossCheckSave('app.min_version', $value);

    expect($this->settings->json('app.min_version'))->toEqual($value);
});

it('checks document number prefixes are 2 to 6 capital letters', function (): void {
    $good = ['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'CRN', 'prescription' => 'RX'];
    crossCheckRefused('documents.number_prefix', [...$good, 'prescription' => 'rx'], 'prescription must be 2 to 6 capital letters');
    crossCheckRefused('documents.number_prefix', [...$good, 'receipt' => 'R'], 'receipt must be 2 to 6 capital letters');
    crossCheckRefused('documents.number_prefix', [...$good, 'invoice' => 'inv'], 'invoice must be 2 to 6 capital letters');
    crossCheckRefused('documents.number_prefix', [...$good, 'credit_note' => 'CREDITN'], 'credit_note must be 2 to 6 capital letters');
    crossCheckRefused('documents.number_prefix', [...$good, 'quote' => 'QT'], 'holds the unknown document kind quote');
    crossCheckSave('documents.number_prefix', [...$good, 'receipt' => 'DRCPT']);

    expect($this->settings->json('documents.number_prefix')['receipt'])->toBe('DRCPT');
});

// plan-WP-13 decision 34: every number of a paper is unique, and each kind counts for itself.
it('gives no two kinds of paper the same letters, now or later', function (): void {
    $good = ['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'CRN', 'prescription' => 'RX'];
    crossCheckRefused('documents.number_prefix', [...$good, 'invoice' => 'RCT'], 'two kinds of paper must not have the same letters');

    crossCheckSave('documents.number_prefix', [...$good, 'receipt' => 'DRC']);
    crossCheckRefused('documents.number_prefix', ['receipt' => 'DRC', 'invoice' => 'RCT', 'credit_note' => 'CRN', 'prescription' => 'RX'], 'RCT was used for receipt before, so invoice cannot take it');
    $this->clock->advance('1 minute');
    crossCheckSave('documents.number_prefix', $good);
    crossCheckRefused('documents.number_prefix', ['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'DRC', 'prescription' => 'RX'], 'DRC was used for receipt before, so credit_note cannot take it');
});

// plan-WP-17 decision 1: a value saved before WP-17 has no letters for prescriptions; the next save asks for all four.
it('asks for the letters of prescriptions too', function (): void {
    crossCheckRefused('documents.number_prefix', ['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'CRN'], 'prescription');
});

// plan-WP-17 decision 31: a typing error here would send every pharmacy to a stranger.
it('takes only an address of our own for the check of a prescription', function (): void {
    config(['app.trusted_hosts' => ['check.dorodi.test'], 'app.url' => 'https://dorodi.test']);
    foreach (['http://check.dorodi.test', 'https://check.dorodi.test/', 'https://check.dorodi.test/rx', 'https://check.dorodi.test:8443', 'https://Check.dorodi.test', 'https://a@check.dorodi.test', 'check.dorodi.test'] as $wrong) {
        crossCheckRefused('rx.check_address', $wrong, 'must look like https://check.example.com');
    }
    crossCheckRefused('rx.check_address', "https://check.dorodi.test\n", 'must not hold control characters');
    crossCheckRefused('rx.check_address', 'https://check.dorodl.test', 'does not answer to that name');
    foreach (['https://check.dorodi.test', 'https://dorodi.test', ''] as $good) {
        $this->clock->advance('1 minute');
        crossCheckSave('rx.check_address', $good);
        expect($this->settings->fresh('rx.check_address'))->toBe($good);
    }
});

// plan-WP-17 decision 41.
it('keeps the numbers of prescriptions in order', function (): void {
    crossCheckRefused('rx.pregnancy_from_age', 56, 'rx.pregnancy_from_age (56) must not be above rx.pregnancy_to_age (55)');
    crossCheckRefused('rx.unsigned_office_minutes', 29, 'rx.unsigned_remind_minutes (30) must not be above rx.unsigned_office_minutes (29)');
    crossCheckSave('rx.unsigned_office_minutes', 30);

    $units = $this->settings->json('rx.ask_above_units');
    crossCheckRefused('rx.ask_above_units', [...$units, 'spoon' => 2], 'may not have the key spoon');
    crossCheckRefused('rx.ask_above_units', [...$units, 'tablet' => 0.5], 'must hold whole numbers only');
    crossCheckRefused('rx.ask_above_units', [...$units, 'tablet' => 0], 'each number must be at least 1');
    crossCheckSave('rx.ask_above_units', [...$units, 'tablet' => 6]);
    expect(array_diff(array_column(DoseUnit::cases(), 'value'), array_keys($units)))->toBe([]);
});

// plan-WP-13 decision 35.
it('keeps a name and an address on every receipt, each on one line', function (): void {
    $good = ['name' => 'Dorodi', 'address' => 'Dhaka', 'phone' => '', 'bin' => ''];
    crossCheckRefused('documents.issuer', [...$good, 'name' => ' '], 'name and address must not be empty');
    crossCheckRefused('documents.issuer', [...$good, 'address' => ''], 'name and address must not be empty');
    crossCheckRefused('documents.issuer', [...$good, 'address' => "Road 1\nDhaka"], 'address must be one line of at most 200 characters');
    crossCheckRefused('documents.issuer', [...$good, 'bin' => str_repeat('1', 31)], 'bin must be one line of at most 30 characters');
    crossCheckRefused('documents.issuer', [...$good, 'logo' => 'x'], 'holds the unknown field logo');
    crossCheckSave('documents.issuer', [...$good, 'phone' => '09600-000000']);

    expect($this->settings->json('documents.issuer')['phone'])->toBe('09600-000000');
});

// plan-WP-13 decision 12.
it('takes a plan of asking the bank again only when its minutes rise', function (): void {
    $good = ['minutes' => [2, 5, 15, 60], 'hourly_hours' => 24, 'nightly_days' => 7];
    crossCheckRefused('payments.check_plan', [...$good, 'minutes' => []], 'minutes must be a list of 1 to 10 numbers');
    crossCheckRefused('payments.check_plan', [...$good, 'minutes' => range(1, 11)], 'minutes must be a list of 1 to 10 numbers');
    crossCheckRefused('payments.check_plan', [...$good, 'minutes' => [2, 2, 5]], 'minutes must rise from one number to the next');
    crossCheckRefused('payments.check_plan', [...$good, 'minutes' => [5, 2]], 'minutes must rise from one number to the next');
    crossCheckRefused('payments.check_plan', [...$good, 'hourly_hours' => [24]], 'hourly_hours and nightly_days must be numbers');
    crossCheckSave('payments.check_plan', [...$good, 'minutes' => [1, 3]]);

    expect($this->settings->json('payments.check_plan')['minutes'])->toBe([1, 3]);
});

it('checks the AI confidence bands: high above medium', function (): void {
    crossCheckRefused('ai.confidence_bands', ['high' => 5000, 'medium' => 5000], 'high (5000) must be above medium (5000)');
    // plan-WP-09 decision 9: the type rule now refuses a text leaf of this int map before the check sees it.
    crossCheckRefused('ai.confidence_bands', ['high' => '9000', 'medium' => 5000], 'ai.confidence_bands must hold whole numbers only');
    crossCheckSave('ai.confidence_bands', ['high' => 9000, 'medium' => 6000]);

    expect($this->settings->json('ai.confidence_bands'))->toEqual(['high' => 9000, 'medium' => 6000]);
});

it('keeps each rate limit in the shape of its default', function (string $key, mixed $value, ?string $message): void {
    if ($message === null) {
        crossCheckSave($key, $value);
        expect($this->settings->json($key))->toEqual($value); // jsonb keeps no key order
    } else {
        crossCheckRefused($key, $value, $message);
    }
})->with([
    'pair' => ['rate_limits.api', [200, 1], null],
    'pair of one' => ['rate_limits.api', [120], 'must be a pair [count, minutes]'],
    'pair as object' => ['rate_limits.api', ['per_user' => [120, 1]], 'must be a pair [count, minutes]'],
    'minutes above a day' => ['rate_limits.exports', [5, 1441], 'minutes must be at most 1440'],
    'per caller' => ['rate_limits.otp_send', ['per_phone' => [3, 60], 'per_device' => [10, 60], 'per_ip' => [20, 60]], null],
    'per caller missing one' => ['rate_limits.otp_send', ['per_phone' => [5, 60]], 'must have exactly the keys per_device, per_ip, per_phone'],
    'per caller bad pair' => ['rate_limits.hw_lookup', ['per_user' => [20, 60], 'per_phone' => [3, 2000]], 'per_phone minutes must be at most 1440'],
    'counts' => ['rate_limits.ai_helper', ['hour' => 20, 'day' => 100], null],
    'per account and per IP (B-A5)' => ['rate_limits.pin_verify', ['per_account' => [3, 30], 'per_ip' => [100, 60]], null],
    'per IP may be left out, the code falls back to 60 per hour (B-A5)' => ['rate_limits.otp_verify', ['per_phone' => [5, 30]], null],
    'per IP bad pair (B-A5)' => ['rate_limits.two_factor', ['per_account' => [5, 5], 'per_ip' => [60]], 'per_ip must be a pair [count, minutes]'],
    'per IP alone (B-A5)' => ['rate_limits.second_step', ['per_ip' => [60, 60]], 'must have exactly the keys per_account, per_ip'],
    'count as pair' => ['rate_limits.ai_helper', ['hour' => [30, 60], 'day' => 200], 'hour must be a count'],
]);

it('refuses a low-data video bitrate not below the standard rendition (check 15, Education module)', function (): void {
    crossCheckSave('videos.standard_max_height', 360);
    crossCheckRefused('videos.low_data_kbps', 800, 'would make the low-data rendition (800 kbps) not below the standard one (360 px = 800 kbps)');
    crossCheckSave('videos.low_data_kbps', 700);
    crossCheckSave('videos.standard_max_height', 720);
    crossCheckSave('videos.low_data_kbps', 1500);
    crossCheckRefused('videos.standard_max_height', 480, 'not below the standard one (480 px = 1200 kbps)');

    expect(LowDataBelowStandard::standardKbps(600))->toBe(1200)
        ->and(LowDataBelowStandard::standardKbps(1080))->toBe(5000)
        ->and(LowDataBelowStandard::standardKbps(359))->toBeNull()
        ->and((new LowDataBelowStandard)->problem('videos.low_data_kbps', 300, SettingScope::global(), $this->clock->now(), $this->settings))->toBeNull();
});

it('refuses an export link that outlives its file (plan-WP-08 decision 47, Accounts module)', function (): void {
    crossCheckShorter('retention.exports.days', 2);
    crossCheckRefused('data_rights.export_link_hours', 49, 'would let an export link (49 hours) outlive its file (2 days = 48 hours)');
    crossCheckSave('data_rights.export_link_hours', 48);
    crossCheckRefused('retention.exports.days', 1, 'would let an export link (48 hours) outlive its file (1 days = 24 hours)');
    crossCheckSave('retention.exports.days', 7);
    crossCheckSave('data_rights.export_link_hours', 168);
});

it('refuses an AI adapter that names an inactive or unknown vendor (registered by the AI module)', function (): void {
    $this->seed(CROSS_CHECK_AI_VENDOR_SEEDER);
    DB::table('ai_vendors')->where('key', 'test_vendor')->update(['is_active' => false]);

    crossCheckRefused('ai.adapter.llm', 'test_vendor', 'names the AI vendor test_vendor, which is not an active vendor');
    crossCheckSave('ai.adapter.llm', 'fake');

    expect($this->settings->enum('ai.adapter.llm'))->toBe('fake')
        ->and((new AdapterIsActiveVendor)->problem('ai.adapter.ocr', 'fake', SettingScope::global(), $this->clock->now(), $this->settings))->toBeNull();
});

it('refuses an AI vendor above the ceiling, and a ceiling below a vendor that is chosen (plan-WP-20)', function (): void {
    $this->seed(CROSS_CHECK_AI_VENDOR_SEEDER);
    DB::table('ai_vendors')->where('key', 'test_vendor')->update(['terms_ref' => 'contract of a test', 'is_active' => true]);
    DB::table('ai_vendors')->where('key', 'self_hosted_stt')->update(['is_active' => true]);

    crossCheckRefused('ai.adapter.stt_batch', 'self_hosted_stt', 'names self_hosted_stt, which ai.vendor_mode (fake) does not allow');
    crossCheckSave('ai.vendor_mode', 'self_hosted');
    crossCheckSave('ai.adapter.stt_batch', 'self_hosted_stt');
    crossCheckRefused('ai.adapter.llm', 'test_vendor', 'names test_vendor, which ai.vendor_mode (self_hosted) does not allow');
    crossCheckRefused('ai.vendor_mode', 'fake', 'would be below ai.adapter.stt_batch (self_hosted_stt)');
});

it('refuses brand colours whose text pairs fail WCAG AA, missing tokens taking design values (check 14)', function (): void {
    // #777777 on white is 4.48:1, #767676 is 4.54:1.
    crossCheckRefused('brand.colour_tokens', ['text' => '#777777'], 'fails WCAG AA contrast 4.5:1 for text on surface (4.48:1)');
    // A light primary under the design white on_primary.
    crossCheckRefused('brand.colour_tokens', ['primary' => '#7FD0C6'], 'on_primary on primary');
    crossCheckRefused('brand.colour_tokens', ['perk' => '#F5D98A'], 'white on perk');
    crossCheckSave('brand.colour_tokens', ['text' => '#767676']);
    crossCheckSave('brand.colour_tokens', ['primary' => '#7FD0C6', 'on_primary' => '#053F3B']);

    expect($this->settings->json('brand.colour_tokens'))->toEqual(['primary' => '#7FD0C6', 'on_primary' => '#053F3B']);
});

// plan-WP-23 decision 6: both versions of the longest film and the cover lie in a folder of 1 GB in memory.
it('refuses a length, a height or a bitrate whose two versions do not fit into the folder of the film cutter, from every side', function (): void {
    crossCheckSave('videos.max_minutes', 45);
    crossCheckRefused('videos.max_minutes', 50, 'the film cutter has 1024 MB');
    crossCheckRefused('videos.standard_max_height', 1080, 'the film cutter has 1024 MB');
    crossCheckSave('videos.standard_max_height', 480);
    crossCheckSave('videos.max_minutes', 80);
    crossCheckRefused('videos.low_data_kbps', 700, 'the film cutter has 1024 MB');
    crossCheckRefused('videos.standard_max_height', 720, 'the film cutter has 1024 MB');
});

it('holds a new length against a height that is only planned', function (): void {
    crossCheckSave('videos.standard_max_height', 1080, from: '2027-02-01 00:00:00');

    crossCheckRefused('videos.max_minutes', 30, 'from 2027-02-01T00:00:00Z');
    crossCheckSave('videos.max_minutes', 20);
});

it('reminds a partner before its order ends (plan-WP-22 decision 14)', function (): void {
    crossCheckRefused('services.answer_hours', 24, 'must be below services.answer_max_hours');
    crossCheckRefused('services.answer_max_hours', 4, 'must be below services.answer_max_hours');
    crossCheckSave('services.answer_max_hours', 48);
    crossCheckSave('services.answer_hours', 24);
});

describe('SMS (plan-WP-15 decisions 6, 10 and 41)', function (): void {
    it('says yes or no for each notice, and takes only names it knows', function (): void {
        $default = app(SettingsService::class)->fresh(SmsByNotice::KEY);

        expect($default)->toEqual([
            'booking_confirmed' => true, 'booking_changed' => true, 'reminder_minutes' => [60], 'payment' => false, 'complaint_answer' => true,
            'support' => false, 'doctor_booking' => true, 'consult_without_prescription' => true,
            'order_ended' => true, 'partner_waiting' => true, 'order_priced' => true,
        ]);
        crossCheckSave(SmsByNotice::KEY, ['payment' => true] + $default);
        // A name that is missing counts as its default, so a later package can add one.
        crossCheckSave(SmsByNotice::KEY, ['booking_confirmed' => false]);
        crossCheckSave(SmsByNotice::KEY, ['reminder_minutes' => []]);
        crossCheckSave(SmsByNotice::KEY, ['reminder_minutes' => [1440, 60, 10]]);

        crossCheckRefused(SmsByNotice::KEY, ['offers' => true], 'does not know offers');
        crossCheckRefused(SmsByNotice::KEY, ['booking_confirmed' => 1], 'booking_confirmed must be true or false');
        crossCheckRefused(SmsByNotice::KEY, ['reminder_minutes' => [30]], '30 is not in reminders.before_consult_minutes');
        crossCheckRefused(SmsByNotice::KEY, ['reminder_minutes' => 60], 'reminder_minutes must be a list');
    });

    it('never knows the name of a notice that always goes', function (string $always): void {
        crossCheckRefused(SmsByNotice::KEY, [$always => false], "does not know {$always}");
    })->with(['security', 'accounts', 'money_leaves', 'call.ringing', 'alerts.critical', 'prescription.changed', 'prescription.note']);

    it('wants every pot, and whole numbers', function (): void {
        $parts = app(SettingsService::class)->fresh(SmsAmounts::PARTS);
        expect($parts)->toEqual(['code_staff' => 300, 'code_known' => 2000, 'code_new' => 700, 'critical' => 200, 'urgent' => 500, 'night_alarm' => 100, 'normal' => 2000]);

        crossCheckSave(SmsAmounts::PARTS, ['normal' => 5000] + $parts);
        crossCheckRefused(SmsAmounts::PARTS, array_diff_key($parts, ['critical' => 0]), 'critical');
        crossCheckRefused(SmsAmounts::PARTS, $parts + ['offers' => 10], 'may not have the key offers');
        crossCheckRefused(SmsAmounts::PARTS, ['normal' => 0] + $parts, 'at least');
        crossCheckRefused(SmsAmounts::PARTS, ['normal' => '10'] + $parts, 'whole numbers only');

        $each = app(SettingsService::class)->fresh(SmsAmounts::PER_PERSON);
        expect($each)->toEqual(['normal_hour' => 5, 'normal_day' => 12, 'urgent_hour' => 10]);
        crossCheckRefused(SmsAmounts::PER_PERSON, ['normal_day' => 4] + $each, 'normal_day (4) must not be below normal_hour (5)');
        crossCheckRefused(SmsAmounts::PER_PERSON, $each + ['critical_hour' => 1], 'may not have the key critical_hour');
    });
});

it('keeps who looked into a record at least as long as the record, whichever of the two is changed', function (): void {
    crossCheckRefused('retention.health_records.years_after_last_activity', 8, 'who looked');
    crossCheckSave('retention.access_logs.years', 9);
    crossCheckSave('retention.health_records.years_after_last_activity', 8);
    expect(fn () => crossCheckShorter('retention.access_logs.years', 7))->toThrow(InvalidSettingValue::class, 'who looked');
});
