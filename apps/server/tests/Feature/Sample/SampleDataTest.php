<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Ids\SystemActor;
use App\Core\Sample\Models\SampleDataRun;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleModeRefusal;
use App\Core\Sample\SampleRunStatus;
use App\Core\Sample\SampleTally;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Foundation\Support\PinHasher;
use App\Providers\SampleDataServiceProvider;
use Carbon\CarbonImmutable;
use Database\Sample\AdminSample;
use Database\Sample\BookingSample;
use Database\Sample\CallSample;
use Database\Sample\CatalogueSample;
use Database\Sample\DoctorsSample;
use Database\Sample\LoginsSample;
use Database\Sample\MedicineSample;
use Database\Sample\MoneySample;
use Database\Sample\PartnerSample;
use Database\Sample\PeopleSample;
use Database\Sample\PerksSample;
use Database\Sample\RuleDataSample;
use Database\Sample\ServiceSample;
use Database\Sample\SupportSample;
use Database\Sample\VaultSample;
use Database\Sample\VideoSample;
use Database\Sample\WebsiteSample;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminNavTree;
use Tests\Support\ContentFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\ReviewPages;
use Tests\Support\SettingsFixtures;

/*
 * The sample data set of WP-05 (plan-WP-05 decisions 21 to 27, R7, R8, R15, R16, R23): reference data from db:seed,
 * then `php artisan sample:seed` in tag order Catalogue > Partner > Logins > People > Doctors > Medicine > RuleData > Admin
 * (plan-WP-09 decision 51: the staff profiles and the website entries) > Website (plan-WP-10 decision 25; what it adds is
 * proven in WebsiteSampleTest) > Video > Booking (plan-WP-12: BookingSampleTest) > Money
 * (plan-WP-13: MoneySampleTest) > Support (plan-WP-15: SupportSampleTest) > Vault (plan-WP-18 decision 55: VaultSampleTest).
 * The login secrets come from phpunit.xml (throwaway test values), never from git.
 */

const SAMPLE_DATA_ROLES = ['PAT', 'FAD', 'CG', 'DOC', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];

/** Every table the sample set writes, with the rows that are sample rows (for the "second seed adds nothing" proof). */
const SAMPLE_DATA_TABLES = [
    'users', 'user_roles', 'user_two_factor', 'persons', 'family_groups', 'family_members', 'caregiver_links',
    'doctors', 'doctor_specialities', 'doctor_credentials', 'files', 'duty_shifts', 'duty_shift_members',
    'departments', 'specialities', 'fee_schedules', 'loyalty_tiers', 'token_earn_rules', 'perk_tiers', 'coupons', 'money_approvals',
    'customer_types', 'packages', 'plans', 'corporate_accounts', 'health_video_topics', 'app_versions',
    'partners', 'partner_services', 'partner_users', 'bionic_customers', 'medicine_import_batches', 'medicines',
    'medicine_interactions', 'rule_sets', 'medicine_rules', 'danger_signs', 'helper_topics', 'medicine_explanations', 'helplines', 'hospitals',
    'critical_value_rules', 'areas', 'setting_definitions', 'ai_vendors', 'ledger_accounts',
    'staff_profiles', 'cms_entries', 'cms_entry_versions', 'cms_topics', 'cms_entry_topics',
    'health_videos', 'health_video_renditions',
    'bookings', 'booking_status_history', 'booking_moves', 'consults', 'intake_forms', 'danger_sign_checks', 'schedule_exceptions', 'slots',
    'checkouts', 'checkout_lines', 'payments', 'payment_events', 'refunds', 'refund_requests', 'money_differences', 'doctor_earnings',
    'service_orders', 'service_order_items', 'service_order_events',
    'vault_items', 'vault_item_pages', 'timeline_entries', 'access_grants',
];

/**
 * What each sample login sees in the admin menu (plan-WP-09 step 4, decisions 46 and 51): the items of
 * resources/js/kit/navigation/admin-nav.ts whose keys its permissions hold, in menu order. A patient or doctor login
 * never reaches the admin panel (wrong_surface), so it sees no menu at all.
 */
const SAMPLE_DATA_MENUS = [
    'PAT' => null, 'FAD' => null, 'CG' => null, 'DOC' => null, 'DUT' => null, 'SUP' => null,
    // The consent log has a key of its own (accounts.consent_log.read): operations and admins only (plan-WP-08 decision 28). So has
    // the message log (support.message_log.read, plan-WP-15 decision 18). The texts of our messages: content editors and admins.
    // The contents of medicines: the medical lead and admins (plan-WP-17 decision 10).
    // The calls of a day: operations and admins (calls.quality.read); what waits for a word of the office: whoever puts a missed
    // consult right (booking.no_shows.override, plan-WP-16).
    // Money and its papers: finance, admins and approvers (payments.ledger.read, plan-WP-13).
    // What we give away: admins, and finance to look (perks.settings.manage, plan-WP-14).
    // The support desk and its tasks: operations and admins. Complaints and the contact page: the medical lead too. The phones of the alarm at
    // night: admins only (plan-WP-15b).
    // How calls are recorded: the medical lead and admins; who asked to see one again: they decide, operations hands it over; the quality
    // reviews: the medical lead only (plan-WP-16, 16b). The sample admin is medical lead too (LoginsSample).
    // Whoever works with patients can report an incident; an emergency access is looked at by the medical lead and admins (plan-WP-19, 19c).
    // The list of misuse: operations and admins, and finance for refunds and coupons (foundation.fraud.work, plan-WP-25).
    // How our services are: operations read it, admins end the messages too (plan-WP-26, 26g).
    // A health worker helps a patient at their side (plan-WP-24, 24c).
    'HW' => ['home', 'help-patients', 'incident', 'security'],
    'PU' => ['home', 'partner-orders', 'incident', 'security'],
    'OPS' => [
        'home', 'partners', 'service-orders', 'bookings', 'consults', 'consults-waiting', 'support', 'complaints', 'reviews', 'consult-notes',
        'contact', 'support-tasks', 'patient-lookup', 'phone-moves', 'data-requests', 'recording-requests', 'incident', 'doctors', 'duty-roster',
        'medicine-rules', 'danger-signs', 'critical-values', 'helper-topics', 'medicine-explanations', 'staff', 'areas', 'helplines', 'hospitals',
        'reports-run', 'report-files', 'consent-log', 'message-log', 'system', 'fraud', 'security',
    ],
    // The page of the AI: finance (its cost), the medical lead and admins (its switches), plan-WP-20.
    'FIN' => ['home', 'service-orders', 'bookings', 'consults-waiting', 'money', 'money-papers', 'perks', 'settings-all', 'ai', 'reports-run', 'report-files', 'fraud', 'security'],
    'CE' => ['home', 'medicine-rules', 'danger-signs', 'critical-values', 'helper-topics', 'medicine-explanations', 'pages', 'blog', 'blog-topics', 'videos', 'video-reports', 'message-texts', 'settings-all', 'helplines', 'hospitals', 'security'],
    'ML' => [
        'home', 'complaints', 'consult-notes', 'contact', 'data-requests', 'recording-rules', 'recording-requests', 'quality-reviews',
        'emergency-access', 'incidents', 'incident', 'doctor-applications', 'doctors', 'specialities', 'duty-roster', 'medicine-contents', 'medicine-rules',
        'danger-signs', 'critical-values', 'helper-topics', 'medicine-explanations', 'videos', 'video-reviews', 'video-reports', 'settings-all', 'ai',
        'helplines', 'hospitals', 'reports-run', 'report-files', 'audit-log', 'recording-views', 'security',
    ],
    'ADM' => [
        'home', 'partners', 'service-orders', 'consults', 'support', 'complaints', 'reviews', 'consult-notes', 'contact', 'support-tasks', 'patient-lookup', 'phone-moves', 'data-requests', 'legal-holds', 'recording-rules', 'recording-requests', 'quality-reviews', 'emergency-access', 'incidents', 'incident', 'doctor-applications', 'doctors', 'specialities', 'duty-roster',
        'medicine-contents', 'medicine-rules', 'danger-signs', 'critical-values', 'helper-topics', 'medicine-explanations', 'money', 'money-papers', 'perks', 'pages', 'blog', 'blog-topics', 'videos', 'video-reviews', 'video-reports', 'consent-texts',
        'message-texts', 'settings-all', 'ai', 'roles', 'staff',
        'staff-approvals', 'areas', 'alarm-phones', 'helplines', 'hospitals', 'brand', 'reports-run', 'report-files', 'consent-log', 'message-log', 'system',
        'deletions', 'fraud', 'audit-log', 'recording-views', 'security',
    ],
    // The key of the library is held by all four roles of the back office (plan-WP-23); approving stays with ML and ADM.
    'APR' => ['home', 'money', 'money-papers', 'videos', 'video-reports', 'settings-all', 'reports-run', 'report-files', 'security'],
];

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
});

afterEach(function (): void {
    // The sample photo of WP-10 is really stored (plan-WP-10 decision 25).
    ContentFixtures::removeObjects();
    // And a real picture for every document of a doctor.
    ReviewPages::sweep();
});

/** @return array<string, int> row count of every sample-set table */
function sampleDataCounts(): array
{
    $counts = [];
    foreach (SAMPLE_DATA_TABLES as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

function sampleDataUserOf(string $code): object
{
    $user = DB::table('users')->where('email', strtolower($code).'@sample.dorodi.invalid')->first();
    expect($user)->not->toBeNull("no sample login for {$code}");

    return $user;
}

function sampleDataSeed(): void
{
    // BookingSample books as the logins do, so what counts is what their roles really allow (beforeEach fakes the lookup).
    app()->forgetInstance(PermissionLookup::class);
    test()->artisan('sample:seed')->assertExitCode(0);
}

function sampleDataReset(): void
{
    test()->artisan('sample:reset')
        ->expectsQuestion('This removes every sample row. Type RESET to continue', 'RESET')
        ->assertExitCode(0);
}

describe('reference data (db:seed)', function (): void {
    it('creates no login: the starter kit Test User is gone and only the system actor exists', function (): void {
        expect(DB::table('users')->pluck('id')->all())->toBe([SystemActor::ID]);
    });

    it('seeds Bangladesh > Barishal > Barguna > its 6 upazilas, with an unchecked BBS code marked SAMPLE- (open question 1)', function (): void {
        $areas = DB::table('areas')->orderBy('code')->get()->keyBy('code');

        expect(array_map('strval', $areas->keys()->all()))->toBe(['10', '1004', '100409', '100428', '100447', '100485', 'BD', 'SAMPLE-100419', 'SAMPLE-100490'])
            ->and($areas['BD']->level)->toBe('country')
            ->and($areas['1004']->parent_id)->toBe($areas['10']->id)
            ->and($areas->where('level', 'upazila')->pluck('parent_id')->unique()->all())->toBe([$areas['1004']->id])
            ->and($areas->where('level', 'upazila')->every(fn (object $area): bool => $area->in_coverage))->toBeTrue()
            ->and($areas['100428']->name_en)->toBe('Barguna Sadar');

        // Idempotent: a second db:seed adds nothing.
        $this->seed(DatabaseSeeder::class);
        expect(DB::table('areas')->count())->toBe(9);
    });
});

describe('sample:seed', function (): void {
    it('gives each of the 14 roles its sample login of the right kind, with phone, PIN and two-step', function (): void {
        sampleDataSeed();

        foreach (SAMPLE_DATA_ROLES as $index => $code) {
            $role = DB::table('roles')->where('code', $code)->sole();
            $user = sampleDataUserOf($code);
            $holders = DB::table('user_roles')
                ->join('users', 'users.id', '=', 'user_roles.user_id')
                ->where('user_roles.role_id', $role->id)->whereNull('user_roles.revoked_at')
                ->where('users.is_sample', true)->whereNotNull('users.pin_hash')
                ->orderBy('users.email')->pluck('users.email')->all();
            // One row per role; ADM also holds ML (CR-02, R18), and PAT FAD, as every head of a family does (SyncPatientSideRoles).
            $expected = match ($code) {
                'ML' => ['adm@sample.dorodi.invalid', 'ml@sample.dorodi.invalid'],
                'FAD' => ['fad@sample.dorodi.invalid', 'pat@sample.dorodi.invalid'],
                // Whoever is on duty or leads a shift is an approved doctor first (ApproveDoctor).
                'DOC' => ['doc@sample.dorodi.invalid', 'dut@sample.dorodi.invalid', 'sup@sample.dorodi.invalid'],
                default => [$user->email],
            };

            expect($holders)->toBe($expected, "role {$code}")
                ->and($user->account_kind)->toBe($role->account_kind)
                ->and($user->status)->toBe('active')
                ->and($user->two_factor_required)->toBeTrue()
                ->and(DB::table('user_two_factor')->where('user_id', $user->id)->where('method', 'pin')->where('enabled', true)->exists())->toBeTrue();

            // Fixed phone block +88013000000NN (NN = 01 to 14) through the blind index (R15), RFC 2606 e-mails.
            $phone = sprintf('+88013000000%02d', $index + 1);
            expect(User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->sole()->email)
                ->toBe(strtolower($code).'@sample.dorodi.invalid');
        }

        // The PIN is stored only as the real PIN hash (keyed by the user id and the pepper, plan-WP-07 decision 11).
        $adm = User::query()->where('email', 'adm@sample.dorodi.invalid')->sole();
        $pins = app(PinHasher::class);
        expect($pins->check($adm->id, (string) config('core.sample.login_pin'), $adm->pin_hash))->toBeTrue()
            ->and($pins->check(sampleDataUserOf('PAT')->id, (string) config('core.sample.login_pin'), $adm->pin_hash))->toBeFalse()
            ->and(str_starts_with((string) $adm->pin_hash, '$argon2id$'))->toBeTrue()
            ->and(Schema::hasColumn('users', 'password'))->toBeFalse();
    });

    it('seeds the dependant without a login in the sample family, next to an active adult, and the caregiver link', function (): void {
        sampleDataSeed();

        $dep = DB::table('persons')->where('display_name', 'Sample DEP (child)')->sole();
        $member = DB::table('family_members')->where('person_id', $dep->id)->whereNull('left_at')->sole();
        $group = DB::table('family_groups')->where('id', $member->family_group_id)->sole();
        $pat = DB::table('persons')->where('user_id', sampleDataUserOf('PAT')->id)->sole();

        expect($dep->user_id)->toBeNull()
            ->and($member->member_role)->toBe('dependant')
            ->and($group->name)->toBe('Sample family')
            ->and($group->holder_user_id)->toBe(sampleDataUserOf('PAT')->id)
            ->and(DB::table('family_members')->where('family_group_id', $group->id)->whereNull('left_at')
                ->whereIn('member_role', ['holder', 'adult'])->pluck('person_id')->sort()->values()->all())
            ->toBe(collect([$pat->id, DB::table('persons')->where('user_id', sampleDataUserOf('FAD')->id)->value('id')])->sort()->values()->all())
            ->and(CarbonImmutable::parse($dep->birth_date)->age)->toBe(6)
            ->and(DB::table('caregiver_links')->where('person_id', $pat->id)->where('caregiver_user_id', sampleDataUserOf('CG')->id)
                ->where('status', 'active')->exists())->toBeTrue();
    });

    it('gives the patient logins the roles real ones would have, and says only how people really are related', function (): void {
        sampleDataSeed();

        $logins = array_map(fn (string $code): string => sampleDataUserOf($code)->id, ['PAT', 'FAD', 'CG']);
        expect(array_intersect($logins, app(SyncPatientSideRoles::class)->mismatchedUserIds()))->toBe([])
            ->and(DB::table('family_members')->whereNotNull('relationship')->distinct()->pluck('relationship')
                ->reject(fn (string $relationship): bool => Relationship::tryFrom($relationship) !== null)->all())->toBe([]);
    });

    it('makes DOC, DUT and SUP approved bookable doctors, DUT and SUP on an instant GP shift covering the seed time', function (): void {
        sampleDataSeed();

        $doctors = DB::table('doctors')->whereIn('bmdc_number', ['SAMPLE-0001', 'SAMPLE-0002', 'SAMPLE-0003'])->get()->keyBy('bmdc_number');
        expect($doctors)->toHaveCount(3)
            ->and($doctors['SAMPLE-0001']->user_id)->toBe(sampleDataUserOf('DOC')->id)
            ->and($doctors->every(fn (object $d): bool => $d->status === 'approved' && $d->is_bookable && $d->is_sample))->toBeTrue()
            ->and(DB::table('doctor_specialities')->where('doctor_id', $doctors['SAMPLE-0001']->id)->count())->toBe(2)
            ->and(DB::table('doctor_credentials')->where('doctor_id', $doctors['SAMPLE-0001']->id)->where('status', 'verified')->value('expires_on'))
            ->toBe('2028-01-15');

        $members = DB::table('duty_shift_members')->join('duty_shifts', 'duty_shifts.id', '=', 'duty_shift_members.duty_shift_id')
            ->whereIn('duty_shift_members.doctor_id', [$doctors['SAMPLE-0002']->id, $doctors['SAMPLE-0003']->id])
            ->where('duty_shifts.kind', 'instant_gp')
            ->where('duty_shifts.starts_at', '<=', '2027-01-15 06:00:00+00')->where('duty_shifts.ends_at', '>', '2027-01-15 06:00:00+00')
            ->pluck('duty_shift_members.role', 'duty_shift_members.doctor_id');
        expect($members->all())->toBe([$doctors['SAMPLE-0002']->id => 'duty_doctor', $doctors['SAMPLE-0003']->id => 'supervisor']);
    });

    it('makes PU the manager of the sample lab with its scoped role', function (): void {
        sampleDataSeed();

        $lab = DB::table('partners')->where('name', 'Sample Barguna Diagnostic Lab')->sole();
        $pu = sampleDataUserOf('PU');

        expect(DB::table('partner_users')->where('partner_id', $lab->id)->where('user_id', $pu->id)->whereNull('revoked_at')->value('role'))->toBe('manager')
            ->and(DB::table('user_roles')->where('user_id', $pu->id)->whereNull('revoked_at')->where('scope_type', 'partner')->value('scope_id'))->toBe($lab->id)
            ->and($lab->kind)->toBe('lab')->and($lab->is_sample)->toBeTrue();
    });

    it('writes the logins file (14 rows, git-ignored storage) without the PIN, and records only its path (plan-WP-07 R27)', function (): void {
        sampleDataSeed();

        $run = SampleDataRun::query()->where('action', 'seed')->sole();
        $file = Storage::disk('local')->get('sample/logins.md') ?? '';
        $rows = array_values(array_filter(explode("\n", $file), fn (string $line): bool => str_starts_with($line, '| ') && ! str_starts_with($line, '| Role')));
        $byRole = collect($rows)->keyBy(fn (string $row): string => trim(explode('|', $row)[1]));

        expect($run->status)->toBe(SampleRunStatus::Ok)
            ->and($run->logins_file)->toBe('storage/app/private/sample/logins.md')
            ->and($rows)->toHaveCount(14)
            ->and($rows[0])->toBe('| PAT | patient | +8801300000001 | /app/sign-in | PIN |')
            ->and($byRole['DOC'])->toContain('| doctor |')->toContain('/console/sign-in')
            ->and($byRole['ADM'])->toContain('| staff (also ML) |')->toContain('/admin/sign-in')
            ->and($byRole['PU'])->toContain('| partner |')->toContain('/admin/sign-in')
            ->and($file)->toContain('PIN: SAMPLE_LOGIN_PIN in apps/server/.env')
            ->and($file)->toContain('code: see /dev/messages')
            ->and($file)->not->toContain((string) config('core.sample.login_pin'))
            ->and($file)->not->toContain('@sample.dorodi.invalid');
    });

    it('holds the rest of the set: 20 doctors over 8 specialities, 50 more patients, catalogues, partners, 200 medicines, rule data', function (): void {
        sampleDataSeed();
        $warnDays = app(SettingsService::class)->int('doctors.credential_warn_days');

        $expiringSoon = DB::table('doctor_credentials')->join('doctors', 'doctors.id', '=', 'doctor_credentials.doctor_id')
            ->where('doctors.is_sample', true)->where('doctor_credentials.status', 'verified')
            ->where('doctor_credentials.expires_on', '<=', CarbonImmutable::parse('2027-01-15')->addDays($warnDays)->toDateString())->count();

        expect(DB::table('doctors')->where('is_sample', true)->where('status', 'approved')->where('is_bookable', true)->count())->toBe(20)
            ->and(DB::table('specialities')->count())->toBe(8)
            ->and(DB::table('doctor_specialities')->distinct()->count('speciality_id'))->toBe(8)
            ->and($expiringSoon)->toBe(2)
            ->and(DB::table('persons')->where('is_sample', true)->whereNotNull('user_id')->count())->toBe(53)
            // CG looks after PAT and FAD; nobody else could open such a link.
            ->and(DB::table('caregiver_links')->where('status', 'active')->pluck('caregiver_user_id')->all())->toBe(array_fill(0, 2, sampleDataUserOf('CG')->id))
            ->and(DB::table('fee_schedules')->count())->toBe(8 * 4 * 2 + 1) // and the own price of one doctor
            ->and(DB::table('loyalty_tiers')->where('key', 'like', 'sample_%')->count())->toBe(3)
            // Two sample people switched Silver on; everything else is off (plan-WP-14).
            ->and(DB::table('loyalty_tiers')->where('is_active', true)->pluck('key')->all())->toBe(['sample_silver'])
            ->and(DB::table('perk_tiers')->where('is_active', true)->count())->toBe(0)
            ->and(DB::table('coupons')->where('is_active', true)->pluck('code')->all())->toBe(['SAMPLE50'])
            ->and(DB::table('token_earn_rules')->where('name', 'like', 'Sample%')->count())->toBe(1)
            ->and(DB::table('perk_tiers')->where('key', 'like', 'sample_%')->count())->toBe(2)
            ->and(DB::table('customer_types')->where('key', 'like', 'sample_%')->count())->toBe(2)
            ->and(DB::table('customer_types')->where('is_default', true)->count())->toBe(1)
            ->and(DB::table('packages')->where('code', 'like', 'sample_%')->count())->toBe(3)
            ->and(DB::table('plans')->where('code', 'like', 'sample_%')->count())->toBe(2)
            ->and(DB::table('corporate_accounts')->where('is_sample', true)->count())->toBe(1)
            ->and(DB::table('health_video_topics')->where('key', 'like', 'sample_%')->count())->toBe(6)
            ->and(DB::table('app_versions')->count())->toBe(4)
            ->and(DB::table('partners')->where('is_sample', true)->pluck('kind')->countBy()->sortKeys()->all())
            ->toBe(['clinic' => 2, 'lab' => 2, 'nursing' => 1, 'pharmacy' => 2])
            ->and(DB::table('partner_services')->count())->toBeGreaterThan(7)
            ->and(DB::table('bionic_customers')->where('is_sample', true)->count())->toBe(10)
            ->and(DB::table('medicines')->where('is_sample', true)->count())->toBe(200)
            ->and(DB::table('medicines')->where('brand_name', 'not like', 'Sample %')->count())->toBe(0)
            ->and(DB::table('medicine_import_batches')->where('source', 'sample')->where('status', 'active')->value('row_count'))->toBe(200)
            ->and(DB::table('medicine_interactions')->where('is_sample', true)->count())->toBe(20);

        // One active sample version per rule kind, authored and published by the sample ADM in sample mode (RT-14).
        $sets = DB::table('rule_sets')->where('status', 'active')->get();
        expect($sets->pluck('kind')->sort()->values()->all())->toBe(['critical_values', 'danger_signs', 'helper_topics', 'helplines', 'hospitals', 'medicine_explanations', 'medicine_rules'])
            ->and($sets->every(fn (object $s): bool => $s->sample_mode && $s->created_by === sampleDataUserOf('ADM')->id && $s->published_by === sampleDataUserOf('ADM')->id))->toBeTrue()
            ->and(DB::table('medicine_rules')->distinct()->pluck('list_tag')->sort()->values()->all())->toBe(['A', 'B1', 'B2', 'O', 'blocked'])
            ->and(DB::table('helplines')->where('number', '999')->where('scope', 'national')->exists())->toBeTrue()
            ->and(DB::table('hospitals')->distinct()->count('upazila_id'))->toBe(6)
            ->and(DB::table('critical_value_rules')->pluck('code')->sort()->values()->all())
            ->toBe(DB::table('observation_types')->where('danger_limits', 'required')->orderBy('code')->pluck('code')->all())
            ->and(DB::table('danger_signs')->count())->toBe(11);
    });

    it('adds the WP-09 part: a staff profile for each staff and partner login, and the sample website (decision 51)', function (): void {
        $settings = DB::table('settings')->orderBy('id')->get()->all();
        sampleDataSeed();

        $profiles = DB::table('staff_profiles')->join('users', 'users.id', '=', 'staff_profiles.user_id')
            ->orderBy('users.email')->pluck('staff_profiles.display_name', 'users.email')->all();
        expect($profiles)->toBe([
            'adm@sample.dorodi.invalid' => 'Sample Admin',
            'apr@sample.dorodi.invalid' => 'Sample Approver',
            'ce@sample.dorodi.invalid' => 'Sample Content Editor',
            'fin@sample.dorodi.invalid' => 'Sample Finance',
            'hw@sample.dorodi.invalid' => 'Sample Health Worker',
            'ml@sample.dorodi.invalid' => 'Sample Medical Lead',
            'ops@sample.dorodi.invalid' => 'Sample Operations',
            'pu@sample.dorodi.invalid' => 'Sample Partner Desk',
        ])
            ->and(DB::table('staff_profiles')->whereNotNull('bmdc_number')->pluck('bmdc_number', 'user_id')->all())
            ->toBe([sampleDataUserOf('ML')->id => 'SAMPLE-ML-0001']);

        // Both languages of each slug (the editor makes both on "new", decision 42); every title says Sample.
        $entries = DB::table('cms_entries')->whereIn('slug', array_column(AdminSample::ENTRIES, 1))->orderBy('kind')->orderBy('slug')->orderBy('locale')->get();
        $week = CarbonImmutable::parse('2027-01-15 06:00:00')->addWeek();
        expect($entries->map(fn (object $e): string => "{$e->kind}/{$e->slug}/{$e->locale}/{$e->status}")->all())->toBe([
            'faq/sample-questions/bn/published', 'faq/sample-questions/en/published',
            'legal/terms/bn/published', 'legal/terms/en/published',
            'page/about/bn/published', 'page/about/en/published',
            'post/sample-health-tips/bn/published', 'post/sample-health-tips/en/published',
            'post/sample-winter-care/bn/draft', 'post/sample-winter-care/en/draft',
        ])
            ->and($entries->where('kind', 'legal')->every(fn (object $e): bool => (bool) $e->is_legal_draft))->toBeTrue()
            ->and($entries->where('kind', '<>', 'legal')->every(fn (object $e): bool => ! $e->is_legal_draft))->toBeTrue()
            ->and($entries->where('slug', 'sample-winter-care')->every(fn (object $e): bool => $e->scheduled_version_id !== null
                && CarbonImmutable::parse($e->scheduled_for)->equalTo($week)))->toBeTrue()
            ->and($entries->where('slug', '<>', 'sample-winter-care')->every(fn (object $e): bool => $e->scheduled_for === null))->toBeTrue()
            ->and(DB::table('cms_entry_versions')->whereIn('entry_id', $entries->pluck('id'))->count())->toBe(10)
            ->and(DB::table('cms_entry_versions')->where('title', 'not like', '%Sample%')->count())->toBe(0)
            // No custom role, and of the settings one override alone: the door of the video call (plan-WP-16 decision 42). Every other
            // setting stands as it was, for a clean catalogue.
            ->and(DB::table('roles')->where('is_system', false)->count())->toBe(0)
            ->and(DB::table('settings')->where('key', 'calls.enabled')->get(['scope_type', 'value'])->map(fn (object $row): array => (array) $row)->all())
            ->toBe([['scope_type' => 'global', 'value' => 'true']])
            ->and(DB::table('settings')->where('key', '<>', 'calls.enabled')->orderBy('id')->get()->all())->toEqual($settings);
    });

    it('writes the seed version of WP-10, WP-11, WP-12, WP-13, WP-15 and WP-18 on the run', function (): void {
        sampleDataSeed();

        expect(SampleDataRun::query()->where('action', 'seed')->sole()->seed_version)->toBe('wp11-wp12a-wp13a-wp15b-wp23-wp18-2');
    });

    it('adds no row on a second seed (idempotent, R8: no new rule set version)', function (): void {
        sampleDataSeed();
        $before = sampleDataCounts();

        sampleDataSeed();

        expect(sampleDataCounts())->toBe($before)
            ->and(SampleDataRun::query()->where('action', 'seed')->where('status', 'ok')->count())->toBe(2);
    });
});

describe('sample:reset', function (): void {
    it('leaves reference data plus what R8 keeps: the published rule sets, their author (locked, no role) and the medicine they pin; the consent evidence of PAT, FAD and CG with their profiles; and FIN, whose name stands in the books (all locked, no role)', function (): void {
        $reference = sampleDataCounts();
        sampleDataSeed();
        $adm = sampleDataUserOf('ADM');
        $patients = array_map(fn (string $code): string => sampleDataUserOf($code)->id, ['PAT', 'FAD', 'CG']);
        // An entry of the books is never deleted, only reversed: whoever booked it by hand stays with it (WP-13b).
        $finance = sampleDataUserOf('FIN')->id;
        expect(DB::table('journal_entries')->where('created_by', $finance)->exists())->toBeTrue();
        $pinned = DB::table('medicine_rules')->whereNotNull('medicine_id')->pluck('medicine_id')->all();
        // The consent to a sample consult goes with its consult, through the door of the reset (plan-WP-12, "Sample data"): of the two that
        // are over, and of the nine that were paid.
        $consents = DB::table('consent_records')->whereNull('consult_id')->count();
        expect(DB::table('consent_records')->whereNotNull('consult_id')->count())->toBe(11);
        expect($consents)->toBeGreaterThan(0);

        sampleDataReset();

        $kept = sampleDataCounts();
        $keptIds = [$adm->id, $finance, ...$patients];
        sort($keptIds);
        expect(DB::table('users')->where('is_sample', true)->orderBy('id')->pluck('id')->all())->toBe($keptIds)
            ->and(DB::table('users')->whereIn('id', $keptIds)->where('status', '<>', 'locked')->count())->toBe(0)
            ->and(DB::table('user_roles')->whereIn('user_id', $keptIds)->whereNull('revoked_at')->count())->toBe(0)
            // Every other consent is append-only evidence: kept, and so are the profiles it names.
            ->and(DB::table('consent_records')->count())->toBe($consents)
            ->and(DB::table('persons')->whereIn('user_id', $patients)->count())->toBe(3)
            // With the topics and the medicine texts of the helper (plan-WP-21).
            ->and(DB::table('rule_sets')->where('status', 'active')->count())->toBe(7)
            ->and($pinned)->toHaveCount(1)
            ->and(DB::table('medicines')->pluck('id')->all())->toBe($pinned)
            ->and(DB::table('medicine_import_batches')->count())->toBe(1);

        // Every other table is back to its reference count.
        $r8Tables = ['users', 'user_two_factor', 'persons', 'rule_sets', 'medicine_rules', 'danger_signs', 'helper_topics', 'medicine_explanations', 'helplines', 'hospitals',
            'critical_value_rules', 'medicines', 'medicine_import_batches',
            // The books are never emptied: an account of a sample patient or doctor stays, and stands at 0 (MoneySampleTest).
            'ledger_accounts'];
        foreach (array_diff(SAMPLE_DATA_TABLES, $r8Tables) as $table) {
            expect($kept[$table])->toBe($reference[$table], "table {$table}");
        }
        expect(DB::table('ledger_balances')->where('balance', '<>', 0)->count())->toBe(0);
        expect($kept['users'])->toBe($reference['users'] + 5)
            // PAT, FAD, CG, and the child the parent answered for.
            ->and($kept['persons'])->toBe($reference['persons'] + 4);
    });

    it('seeds again after a reset with no new rule set version, and the author signs in again', function (): void {
        sampleDataSeed();
        // New logins get new accounts in the books, and those of before stay.
        $counts = fn (): array => array_diff_key(sampleDataCounts(), ['ledger_accounts' => 0]);
        $before = $counts();
        sampleDataReset();

        sampleDataSeed();

        expect($counts())->toBe($before)
            ->and(sampleDataUserOf('ADM')->status)->toBe('active');
    });
});

/** The web sign-in of a sample login through the real routes on its own surface; true when it ends signed in. */
function sampleDataSignIn(string $code): bool
{
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    test()->flushSession();
    Cache::flush();
    $kind = LoginsSample::LOGINS[$code];
    $prefix = explode('/', LoginsSample::signInUrl($kind))[1];
    $user = User::query()->where('email', LoginsSample::email($code))->sole();

    $answer = FlowsFixtures::webSignIn($user, $prefix, (string) config('core.sample.login_pin'));
    $location = (string) $answer->headers->get('Location');

    return auth()->guard('web')->id() === $user->id && $answer->isRedirect()
        && ! str_contains($location, 'sign-in') && ! str_contains($location, 'gates');
}

describe('sign-in of the sample logins (plan-WP-07 decision 41)', function (): void {
    beforeEach(function (): void {
        FlowsFixtures::boot();
        sampleDataSeed();
    });

    it('signs each of the 14 logins in through the real flow on its surface (code from the log, then the PIN)', function (): void {
        $failed = array_values(array_filter(SAMPLE_DATA_ROLES, fn (string $code): bool => ! sampleDataSignIn($code)));

        expect($failed)->toBe([]);
    });

    it('shows each of the 14 logins exactly its admin menu, and the patient and doctor logins none (plan-WP-09 step 4)', function (): void {
        // The real permission lookup: the file's beforeEach fakes it with every Foundation key (FactorsFixtures::allowSettings).
        app()->forgetInstance(PermissionLookup::class);
        $menus = [];
        foreach (SAMPLE_DATA_ROLES as $code) {
            expect(sampleDataSignIn($code))->toBeTrue("sign-in {$code}");
            $response = $this->withHeaders(SettingsFixtures::inertia())->get('/admin');
            $this->flushHeaders();
            $menus[$code] = $response->getStatusCode() === 200
                ? AdminNavTree::visibleItems($response->json('props.auth.permissions'))
                : ($response->getStatusCode() === 403 ? null : "status {$response->getStatusCode()}");
        }

        expect($menus)->toBe(SAMPLE_DATA_MENUS);
    });

    it('resets after the logins signed in, seeds again, and they sign in again', function (): void {
        foreach (SAMPLE_DATA_ROLES as $code) {
            expect(sampleDataSignIn($code))->toBeTrue("first sign-in {$code}");
        }

        sampleDataReset();
        sampleDataSeed();

        $failed = array_values(array_filter(SAMPLE_DATA_ROLES, fn (string $code): bool => ! sampleDataSignIn($code)));
        expect($failed)->toBe([]);
    });
});

describe('production guards (decision 26, RT-07)', function (): void {
    it('refuses when APP_ENV is production, and writes nothing', function (): void {
        app()->detectEnvironment(fn (): string => 'production');

        $this->artisan('sample:seed')->expectsOutputToContain('APP_ENV is production')->assertExitCode(1);
        expect(DB::table('users')->where('is_sample', true)->count())->toBe(0);
    });

    it('refuses when sample mode is off, and writes nothing', function (): void {
        $this->actingAs(User::factory()->create());
        app(SettingsService::class)->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');

        $this->artisan('sample:seed')->expectsOutputToContain('system.sample_mode is off')->assertExitCode(1);
        expect(DB::table('users')->where('is_sample', true)->count())->toBe(0)
            ->and(SampleDataRun::query()->count())->toBe(0);
    });

    it('refuses again inside each part when sample mode is off (the per-seed check)', function (string $class): void {
        $this->actingAs(User::factory()->create());
        app(SettingsService::class)->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');

        expect(fn () => app($class)->seed(new SampleTally))->toThrow(SampleModeRefusal::class);
    })->with([CatalogueSample::class, PartnerSample::class, LoginsSample::class, PerksSample::class, PeopleSample::class, DoctorsSample::class, MedicineSample::class, RuleDataSample::class, AdminSample::class, WebsiteSample::class, VideoSample::class, BookingSample::class, MoneySample::class, ServiceSample::class, SupportSample::class, VaultSample::class, CallSample::class]);

    it('refuses when a login secret is missing or malformed, and rolls every part back', function (string $key, ?string $value): void {
        config(["core.sample.{$key}" => $value]);

        $this->artisan('sample:seed')->expectsOutputToContain('SAMPLE_LOGIN_')->assertExitCode(1);
        expect(DB::table('users')->where('is_sample', true)->count())->toBe(0)
            ->and(DB::table('specialities')->count())->toBe(0)
            ->and(SampleDataRun::query()->sole()->status)->toBe(SampleRunStatus::Failed);
    })->with([
        'PIN missing' => ['login_pin', null],
        'PIN not 6 digits' => ['login_pin', '12345'],
        'PIN too easy to guess' => ['login_pin', '123456'],
        'PIN all one digit' => ['login_pin', '777777'],
    ]);

    it('registers every part in tag order in local and testing, and nothing in production', function (): void {
        $order = [CatalogueSample::class, PartnerSample::class, LoginsSample::class, PerksSample::class, PeopleSample::class, DoctorsSample::class, MedicineSample::class, RuleDataSample::class, AdminSample::class, WebsiteSample::class, VideoSample::class, BookingSample::class, MoneySample::class, ServiceSample::class, SupportSample::class, VaultSample::class, CallSample::class];

        expect(SampleDataServiceProvider::partsFor('production'))->toBe([])
            ->and(SampleDataServiceProvider::partsFor('staging'))->toBe([])
            ->and(SampleDataServiceProvider::partsFor('local'))->toBe($order)
            ->and(SampleDataServiceProvider::partsFor('testing'))->toBe($order)
            ->and(array_map(fn (object $part): string => $part::class, iterator_to_array(app()->tagged(SampleMode::DATA), false)))->toBe($order);
    });
});
