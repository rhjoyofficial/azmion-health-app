<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Prescriptions\Models\Medicine;
use Carbon\CarbonImmutable;
use Database\Seeders\Admin\AreaSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Fixtures of the WP-09 rule data tests (group C, decisions 12 to 21). A class, not Pest helper functions, so every
 * test file can use them without two files declaring the same global function (CLAUDE.md trap). Rule sets are built
 * through RuleSetFixtures (the lead's one helper); this class holds the logins, the medicine list and one valid entry
 * of each kind as a form or a CSV line sends it.
 */
final class RuleDataFixtures
{
    /** The URL word of each kind (decision 46: literal list routes, with dashes). */
    public const array WORDS = [
        'medicine_rules' => 'medicine-rules',
        'danger_signs' => 'danger-signs',
        'critical_values' => 'critical-values',
        'helplines' => 'helplines',
        'hospitals' => 'hospitals',
        'helper_topics' => 'helper-topics',
        'medicine_explanations' => 'medicine-explanations',
    ];

    /** The clock, the settings catalogue (sample mode on), the permission catalogue and the Barguna areas. */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        $clock = TestClock::install($at);
        test()->seed(SettingDefinitionSeeder::class);
        test()->seed(PermissionCatalogueSeeder::class);
        test()->seed(AreaSeeder::class);

        return $clock;
    }

    /**
     * A staff login holding these roles (permission-matrix.php decides: ML manages, OPS and CE read, ADM reads and
     * manages only while it also holds ML).
     *
     * @param  list<string>  $roles
     */
    public static function staff(array $roles): User
    {
        $user = User::factory()->kind('staff')->create();
        foreach ($roles as $code) {
            UserRole::factory()->code($code)->create(['user_id' => $user->id]);
        }

        return $user->refresh();
    }

    /** Signs $user in for a service call, on a device session with a step-up confirmed now when $stepUp. */
    public static function signIn(User $user, bool $stepUp = false): User
    {
        test()->actingAs($user);
        FactorsFixtures::device($user, $stepUp ? CarbonImmutable::now() : null);

        return $user;
    }

    /**
     * A staff login on the admin surface through a real web device session (what the route middleware checks), with
     * a step-up confirmed now when $stepUp.
     *
     * @param  list<string>  $roles
     */
    public static function adminLogin(array $roles, bool $stepUp = false): User
    {
        $user = self::staff($roles);
        $session = FlowsFixtures::webSession($user, Surface::Admin);
        if ($stepUp) {
            DB::table('device_sessions')->where('id', $session[SignInFlow::SESSION_DEVICE])
                ->update(['step_up_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP')]);
        }
        test()->actingAs($user)->withSession($session);

        return $user;
    }

    /** @return array<string, string> the headers of an Inertia visit (the answer is the page object as JSON) */
    public static function inertia(?string $referer = null): array
    {
        return array_filter([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'Referer' => $referer,
        ], fn (?string $value): bool => $value !== null);
    }

    /** The list page of $kind. */
    public static function listUrl(RuleSetKind $kind): string
    {
        return '/admin/rule-data/'.self::WORDS[$kind->value];
    }

    /** A page or action URL under one version: setUrl($kind, $id, 'entries'). */
    public static function setUrl(RuleSetKind $kind, string $setId, string $tail = ''): string
    {
        return self::listUrl($kind).'/'.$setId.($tail === '' ? '' : '/'.$tail);
    }

    /** A medicine of the list with this generic name (the medicine rules check names against it, decision 18). */
    public static function medicine(string $generic = 'paracetamol'): string
    {
        return (string) Medicine::factory()->create(['generic_name' => $generic])->getKey();
    }

    /**
     * One valid entry of $kind as the form or a CSV line sends it (cells as text), with $values over it. The medicine
     * rule names `paracetamol`, the helpline is the national 999 row, the hospital sits in Amtali (AreaSeeder): call
     * boot() (and medicine() for a medicine rule) first.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function validEntry(RuleSetKind $kind, array $values = []): array
    {
        $entry = match ($kind) {
            RuleSetKind::MedicineRules => [
                'generic_name' => 'paracetamol', 'medicine_id' => null, 'list_tag' => 'B1',
                'applies_when' => '{"label_not":"follow_up"}', 'on_violation' => 'warn',
                'reason_en' => 'List B-1: usually only in a follow-up.', 'reason_bn' => null, 'note' => null,
            ],
            RuleSetKind::DangerSigns => [
                'code' => 'chest_pain', 'label_bn' => 'বুকে ব্যথা', 'label_en' => 'Chest pain', 'applies_to' => 'all',
                'action' => 'emergency_first', 'ai_trigger_phrases_bn' => 'বুকে ব্যথা | বুকে চাপ',
                'ai_trigger_phrases_en' => 'chest pain | chest pressure',
            ],
            RuleSetKind::CriticalValues => [
                'code' => 'potassium', 'unit' => 'mmol/L', 'low_critical' => '2.8', 'high_critical' => '6.0',
                'message_bn' => 'পটাশিয়াম বিপজ্জনক মাত্রায়।', 'message_en' => 'Potassium is at a dangerous level.',
            ],
            RuleSetKind::Helplines => [
                'name_en' => 'National emergency', 'name_bn' => 'জাতীয় জরুরি সেবা', 'number' => '999',
                'scope' => 'national', 'area_code' => null, 'available' => '24/7',
            ],
            RuleSetKind::Hospitals => [
                'upazila_code' => '100409', 'name_en' => 'Amtali Upazila Health Complex',
                'name_bn' => 'আমতলী উপজেলা স্বাস্থ্য কমপ্লেক্স', 'kind' => 'upazila_health_complex', 'phone' => '01300000501',
                'address' => 'Amtali', 'has_emergency' => 'yes', 'lat' => '22.139000', 'lng' => '90.229000',
            ],
            RuleSetKind::HelperTopics => [
                'code' => 'fever', 'title_bn' => 'নমুনা: জ্বর', 'title_en' => 'Sample: fever', 'body_bn' => 'নমুনা লেখা।', 'body_en' => 'Sample text.',
                'phrases_bn' => 'জ্বর | গা গরম', 'phrases_en' => 'fever | jor', 'speciality' => null, 'source' => 'Test',
            ],
            RuleSetKind::MedicineExplanations => [
                'content' => 'paracetamol', 'used_for_bn' => 'নমুনা: কিসের ওষুধ।', 'used_for_en' => 'Sample: what it is for.',
                'cautions_bn' => 'নমুনা: সতর্কতা।', 'cautions_en' => 'Sample: be careful.', 'source' => 'Test',
            ],
        };

        return [...$entry, ...$values];
    }

    /**
     * One line for every value that needs danger limits (plan-WP-18 decision 25 b): without them a danger list is not published. The limits
     * are the widest the form takes and mean nothing.
     *
     * @return list<array<string, mixed>>
     */
    public static function everyDangerEntry(): array
    {
        return DB::table('observation_types')->where('is_active', true)->where('danger_limits', 'required')->orderBy('sort_order')->get()
            ->map(fn (stdClass $type): array => ['code' => $type->code, 'unit' => $type->unit, 'low_critical' => $type->plausible_min, 'high_critical' => $type->plausible_max])->all();
    }

    /** The danger list needs a line for every kind of value that must have one (plan-WP-18 decision 27): writes those $setId lacks. No other kind asks for more. */
    public static function restOfTheList(RuleSetKind $kind, string $setId): void
    {
        if ($kind !== RuleSetKind::CriticalValues) {
            return;
        }
        $there = DB::table('critical_value_rules')->where('rule_set_id', $setId)->pluck('code')->all();
        foreach (self::everyDangerEntry() as $entry) {
            in_array($entry['code'], $there, true) || RuleSetFixtures::entry($kind, $setId, $entry);
        }
    }

    /** Turns sample mode off as the system (no active rule set may be a sample version then, check 11). */
    public static function sampleModeOff(): void
    {
        app(SettingsService::class)->asSystem()->set('system.sample_mode', false, SettingScope::global(), 'Real medical leads named (test)');
    }

    /**
     * A fake NamedClinicians that names exactly these user ids (the real reader is group B's
     * Foundation\Support\NamedMedicalLeads; decision 15 is tested against this fake).
     *
     * @param  list<string>  $userIds
     */
    public static function nameMedicalLeads(array $userIds): void
    {
        app()->instance(NamedClinicians::class, new class($userIds) implements NamedClinicians
        {
            /** @param list<string> $userIds */
            public function __construct(private readonly array $userIds) {}

            public function isNamedMedicalLead(string $userId): bool
            {
                return in_array($userId, $this->userIds, true);
            }
        });
    }

    /** @return list<string> the audit actions written on $subjectId, oldest first */
    public static function audits(string $subjectId): array
    {
        return DB::table('audit_logs')->where('subject_id', $subjectId)->orderBy('occurred_at')->orderBy('id')
            ->pluck('action')->map(fn (mixed $action): string => (string) $action)->all();
    }
}
