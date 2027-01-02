<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\ConsultChecklistItem;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Prescriptions\Checks\CheckedCase;
use App\Modules\Prescriptions\Checks\CheckedLine;
use App\Modules\Prescriptions\Checks\CheckPrescription;
use App\Modules\Prescriptions\Checks\CheckResult;
use App\Modules\Prescriptions\Checks\Content;
use App\Modules\Prescriptions\Checks\Finding;
use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\SafetyFacts;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionVersionFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** Fixtures of the prescription tests (WP-17). Call boot() first: the settings, and a clock that stands at the real time. */
final class RxFixtures
{
    /** The database looks at its own clock when somebody signs, so the frozen clock of a test starts at the real time (plan-WP-17, "Order of work"). */
    public static function boot(): TestClock
    {
        SettingsFixtures::boot();

        return TestClock::install(self::databaseNow());
    }

    /** With the roles and their rights, for tests that go through the routes. */
    public static function bootWithRoles(): TestClock
    {
        // Not boot(): the settings fixtures put a lookup in place that knows the keys of the settings only, and every route would say 403.
        FlowsFixtures::boot();

        return TestClock::install(self::databaseNow());
    }

    /**
     * A consult whose call is over, with its doctor signed in on the console.
     *
     * @param  array<string, mixed>  $values
     * @return array{0: Consult, 1: User}
     */
    public static function writing(array $values = [], ?Person $person = null): array
    {
        $doctor = ApplyFixtures::doctor();
        $booking = Booking::factory()->create(['slot_id' => Slot::factory()->create(['doctor_id' => $doctor->id])->id, ...($person === null ? [] : ['person_id' => $person->id])]);
        $consult = Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]);
        $consult->update(['status' => 'ended', 'ended_at' => app(Clock::class)->now(), 'service_outcome' => 'enough', ...$values]);
        self::ticked($consult);

        return [$consult->refresh(), ApplyFixtures::signIn($doctor)];
    }

    /**
     * The same with the booking as it stands in life after a call: only then may the doctor open the record.
     *
     * @param  array<string, mixed>  $values
     * @return array{0: Consult, 1: User}
     */
    public static function treating(array $values = []): array
    {
        [$consult, $login] = self::writing($values);
        self::callOver($consult);

        return [$consult, $login];
    }

    public static function callOver(Consult $consult): void
    {
        DB::table('slots')->whereIn('id', DB::table('bookings')->select('slot_id')->where('id', $consult->booking_id))->update(['status' => 'booked', 'booking_id' => $consult->booking_id]);
        DB::table('bookings')->where('id', $consult->booking_id)->update(['status' => 'completed']);
    }

    /** Signed in anew: the days a test lets pass end the old login. */
    public static function freshLogin(User $doctor): void
    {
        ApplyFixtures::signIn($doctor);
        DB::table('device_sessions')->where('user_id', $doctor->id)->update(['created_at' => app(Clock::class)->now()]);
    }

    /** A supervisor: a doctor, who works on the console and never in the admin area. Signed in, with a fresh second step when $stepUp. */
    public static function supervisor(bool $stepUp = true): User
    {
        $doctor = ApplyFixtures::doctor();
        UserRole::factory()->code('SUP')->create(['user_id' => $doctor->user_id]);

        return self::onConsole(User::query()->findOrFail($doctor->user_id), $stepUp);
    }

    /** This login on the console, with a fresh second step when $stepUp. */
    public static function onConsole(User $user, bool $stepUp = true): User
    {
        self::freshLogin($user);
        DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => $stepUp ? app(Clock::class)->now() : null]);

        return $user;
    }

    /** Every point of the checklist has its tick. */
    public static function ticked(Consult $consult): void
    {
        foreach (['said_name_degree', 'confirmed_age_identity', 'adult_present_for_child'] as $point) {
            ConsultChecklistItem::query()->create(['consult_id' => $consult->id, 'item_key' => $point, 'done_at' => app(Clock::class)->now()]);
        }
    }

    /**
     * What the page sends for one medicine of the list.
     *
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    public static function lineInput(string $contents = 'paracetamol', array $over = []): array
    {
        $medicineId = array_key_exists('medicineId', $over) ? $over['medicineId'] : Medicine::factory()->create(['generic_name' => $contents])->id;

        return [...['key' => 'new-'.Str::random(6), 'medicineId' => $medicineId, 'route' => 'oral', 'kind' => 'marks', 'unit' => 'tablet',
            'morning' => '1', 'noon' => '0', 'night' => '1', 'food' => 'after_food', 'days' => 5], ...$over];
    }

    /**
     * The whole draft as the page sends it.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    public static function draftInput(array $lines, ?string $version = null, array $over = []): array
    {
        return [...['version' => $version, 'diagnosis' => 'Fever', 'adviceBn' => null, 'adviceEn' => null, 'followUpAfterDays' => null,
            'facts' => ['allergies' => ['answer' => 'none', 'said' => []], 'pregnancy' => 'no', 'weight' => ['kg' => null, 'not_known' => true], 'age_years' => 40],
            'lines' => $lines, 'tests' => [], 'answers' => []], ...$over];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $over
     * @return TestResponse<Response>
     */
    public static function save(Consult $consult, array $lines, ?string $version = null, array $over = []): TestResponse
    {
        return test()->putJson("/console/consults/{$consult->id}/prescription", self::draftInput($lines, $version, $over));
    }

    /** Saves, looks at the preview and gives the hash the page would send with "sign". */
    public static function hash(Consult $consult, ?string $version): string
    {
        return (string) test()->postJson("/console/consults/{$consult->id}/prescription/preview", ['version' => $version])->assertOk()->json('wordsHash');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    public static function post(string $url, array $data, ?string $key = null): TestResponse
    {
        return test()->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])->postJson($url, $data);
    }

    /** The change that is open is signed with this content alone. The doctor is signed in. */
    public static function signedChange(Consult $consult, string $contents): Prescription
    {
        return self::signed($consult, $contents, (string) test()->getJson("/console/consults/{$consult->id}/prescription")->assertOk()->json('draft.version'));
    }

    /**
     * One prescription signed through the routes.
     *
     * @param  array<string, mixed>  $line  other fields of the one medicine
     * @param  array<string, mixed>  $over  other fields of the draft
     */
    public static function signed(Consult $consult, string $contents = 'paracetamol', ?string $version = null, array $line = [], array $over = []): Prescription
    {
        $saved = self::save($consult, [self::lineInput($contents, $line)], $version, $over)->assertOk();
        self::post("/console/prescriptions/{$saved->json('prescriptionId')}/sign", ['wordsHash' => self::hash($consult, $saved->json('version'))])->assertOk();

        return Prescription::query()->findOrFail($saved->json('prescriptionId'));
    }

    /** Somebody of ours sets the address of the check page, as on the settings page, so that it stands in the history. */
    public static function checkAddress(string $address): void
    {
        $before = auth()->user();
        auth()->setUser(User::factory()->create());
        FactorsFixtures::allowSettings();
        app(SettingsService::class)->set('rx.check_address', $address, SettingScope::global(), 'test');
        $before === null ? auth()->logout() : auth()->setUser($before);
    }

    public static function databaseNow(): CarbonImmutable
    {
        return CarbonImmutable::parse(DB::selectOne('SELECT clock_timestamp() AS now')->now)->utc();
    }

    /** A consult whose call is over: this doctor writes now. */
    public static function ended(array $values = []): Consult
    {
        $consult = Consult::factory()->inProgress()->create(['video_seconds' => 600]);
        $consult->update(['status' => 'ended', 'ended_at' => app(Clock::class)->now(), 'service_outcome' => 'enough', ...$values]);

        return $consult->refresh();
    }

    public static function doctorOf(Consult $consult): User
    {
        return User::query()->findOrFail(Doctor::query()->whereKey($consult->doctor_id)->value('user_id'));
    }

    public static function draft(Consult $consult, array $values = []): PrescriptionVersion
    {
        $prescription = Prescription::factory()->create(['consult_id' => $consult->id]);

        return PrescriptionVersion::factory()->create(['prescription_id' => $prescription->id, 'advice_bn' => null, 'safety_facts_enc' => (new SafetyFacts(allergies: 'none'))->toJson(), ...$values]);
    }

    /** A line with a medicine of the list; "amoxicillin + clavulanic acid" makes a mixture. */
    public static function line(PrescriptionVersion $version, string $contents, array $values = []): PrescriptionItem
    {
        $medicine = Medicine::factory()->create(['generic_name' => $contents]);

        return PrescriptionItem::factory()->create(['version_id' => $version->id, 'medicine_id' => $medicine->id, 'generic_snapshot' => $contents,
            'sort' => PrescriptionItem::query()->where('version_id', $version->id)->count() + 1, ...$values]);
    }

    /** A line whose brand the doctor typed. */
    public static function typed(PrescriptionVersion $version, string $brand, string $contents, array $values = []): PrescriptionItem
    {
        return PrescriptionItem::factory()->create(['version_id' => $version->id, 'medicine_id' => null, 'name_snapshot' => mb_strtoupper($brand), 'generic_snapshot' => $contents,
            'sort' => PrescriptionItem::query()->where('version_id', $version->id)->count() + 1, ...$values]);
    }

    /**
     * The active rules: "allow" for these contents, and the rows given.
     *
     * @param  list<string>  $allowed
     * @param  list<array<string, mixed>>  $rows
     */
    public static function rules(array $allowed, array $rows = []): string
    {
        $entries = array_map(static fn (string $name): array => ['generic_name' => $name, 'list_tag' => 'O', 'on_violation' => 'allow', 'applies_when' => '{}', 'reason_en' => null], $allowed);

        return RuleSetFixtures::activeSet(RuleSetKind::MedicineRules, [...$entries, ...$rows]);
    }

    /** A signed prescription of the same person, from another consult of another doctor. */
    public static function signedFor(string $personId, string $contents, array $line = []): Prescription
    {
        $booking = Booking::factory()->create(['person_id' => $personId]);
        $version = self::draft(Consult::factory()->inProgress()->create(['booking_id' => $booking->id, 'video_seconds' => 600]));
        self::line($version, $contents, $line);
        PrescriptionVersionFactory::sign($version);

        return Prescription::query()->findOrFail($version->prescription_id);
    }

    /** Husband and wife: somebody of the office, by the login they have at home, and this person are two adults of one family, without a child and without a share. */
    public static function marry(User $office, Person $person): void
    {
        [$atHome, $record] = BookingFixtures::signedUp();
        PayFixtures::samePhone($office, $atHome);
        PeopleFixtures::adult(PeopleFixtures::group($person), $record, manages: false);
    }

    public static function hide(Prescription $prescription, ?User $from = null): void
    {
        PrivacyRule::factory()->create(['person_id' => $prescription->person_id, 'item_type' => 'prescription', 'item_id' => $prescription->id, 'hidden_from_user_id' => $from?->id]);
    }

    public static function check(PrescriptionVersion $version): CheckResult
    {
        $prescription = Prescription::query()->findOrFail($version->prescription_id);

        return app(CheckPrescription::class)->check($version->refresh(), $prescription, app(ConsultStates::class)->get($prescription->consult_id));
    }

    /**
     * What the checker said, short: "stop rule amoxicillin ...".
     *
     * @param  list<Finding>  $findings
     * @return list<string>
     */
    public static function told(array $findings): array
    {
        return array_map(static fn (Finding $one): string => "{$one->level->value} {$one->kind} {$one->textEn}", $findings);
    }

    /** One case without a database: one line "MEDICINE" with these contents. */
    public static function oneCase(array $values = [], array $contents = ['c1' => 'alpha'], ?DoseLine $dose = null, bool $prior = false): CheckedCase
    {
        $line = new CheckedLine('line-1', 'MEDICINE', array_map(static fn (string $id, string $name): Content => new Content($id, $name), array_keys($contents), $contents),
            $dose ?? self::dose(), medicineId: 'medicine-1', priorConfirmed: $prior);

        return new CheckedCase(...[...[
            'lines' => [$line], 'mode' => 'video', 'label' => 'first', 'videoSeconds' => 600, 'videoSecondsNeeded' => 120, 'today' => '2027-01-15', 'ageYears' => 40,
            'facts' => new SafetyFacts(allergies: 'none', pregnancy: 'no'), 'rules' => [], 'pairs' => [], 'allergies' => [], 'running' => [], 'priorDays' => [],
            'askAbove' => ['tablet' => 4], 'isPractice' => true, 'visitAfterDays' => null,
        ], ...$values]);
    }

    public static function dose(ScheduleKind $kind = ScheduleKind::Marks, int $tenths = 10, ?int $days = 5, bool $untilNextVisit = false): DoseLine
    {
        return new DoseLine($kind, DoseUnit::Tablet, morning: $tenths, noon: 0, night: 0, weekDays: $kind === ScheduleKind::Weekly ? [1] : null, days: $days, untilNextVisit: $untilNextVisit);
    }
}
