<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleTally;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use Faker\Factory as FakerFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * More people (plan-WP-05 decision 27, fourth in tag order): 17 approved doctors (20 with the three logins) over the 8
 * specialities, 2 of them with a credential inside doctors.credential_warn_days; 50 patients in families of 2 and 3
 * adults with dependants, and one more caregiver. None of them can sign in (no PIN, no phone); they fill lists.
 * Names come from one seeded faker (20261214), so every run writes the same people (decision 25).
 */
final class PeopleSample extends SamplePart
{
    public const int DOCTORS = 17;

    public const int PATIENTS = 50;

    /** Doctors whose credential expires inside the warning window (days after the seed date). */
    private const array EXPIRING_SOON = [5 => 20, 6 => 45];

    /** [adults, dependants] per family, in patient order. */
    private const array FAMILIES = [[2, 1], [2, 1], [2, 1], [2, 1], [2, 1], [3, 2], [3, 2], [3, 2], [3, 2], [3, 2]];

    private const int FAKER_SEED = 20261214;

    private const array BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    public static function doctorEmail(int $n): string
    {
        return sprintf('doctor-%04d@sample.dorodi.invalid', $n);
    }

    public static function patientEmail(int $n): string
    {
        return sprintf('patient-%03d@sample.dorodi.invalid', $n);
    }

    protected function write(SampleTally $tally): void
    {
        $faker = FakerFactory::create('en_US');
        $faker->seed(self::FAKER_SEED);
        $now = $this->clock->now();
        $today = DhakaTime::date($now);
        $specialities = array_keys(CatalogueSample::SPECIALITIES);
        $doctorRole = DB::table('roles')->where('code', 'DOC')->value('id');
        $patientRole = DB::table('roles')->where('code', 'PAT')->value('id');

        for ($i = 1; $i <= self::DOCTORS; $i++) {
            $n = $i + 3; // SAMPLE-0001 to 0003 are the DOC, DUT and SUP logins
            $sex = $i % 2 === 0 ? 'male' : 'female';
            $name = 'Dr. '.$faker->firstName($sex).' '.$faker->lastName();
            $userId = $this->person($tally, self::doctorEmail($n), 'doctor', (string) $doctorRole);
            $slug = $specialities[$i % count($specialities)];
            $this->doctor($tally, $userId, sprintf('SAMPLE-%04d', $n), $name, $sex, [$slug], $today, self::EXPIRING_SOON[$i] ?? 365);
        }

        $upazilas = array_values(self::upazilas());
        $persons = [];
        for ($n = 1; $n <= self::PATIENTS; $n++) {
            $sex = $n % 2 === 0 ? 'male' : 'female';
            $name = $faker->firstName($sex).' '.$faker->lastName();
            $userId = $this->person($tally, self::patientEmail($n), 'patient', (string) $patientRole);
            $persons[$n] = ['user' => $userId, 'person' => $this->ensure($tally, 'persons', ['user_id' => $userId], [
                'display_name' => $name, 'birth_date' => $faker->dateTimeBetween('1950-01-01', '2005-12-31')->format('Y-m-d'), 'sex' => $sex,
                'upazila_id' => $upazilas[$n % count($upazilas)], 'preferred_language' => $n % 5 === 0 ? 'en' : 'bn',
                'blood_group' => $faker->randomElement(self::BLOOD_GROUPS), 'completeness_pct' => 60, 'created_by' => $userId, 'is_sample' => true,
            ])];
        }

        $maxMembers = app(SettingsService::class)->int('family.max_members');
        $next = 1;
        $child = 0;
        foreach (self::FAMILIES as $index => [$adults, $dependants]) {
            $holder = $persons[$next];
            // plan-WP-08 decision 12: the group points at its holder member row, written next in this transaction.
            $holderRow = (string) Str::uuid7();
            $family = $this->ensure($tally, 'family_groups', ['name' => sprintf('Sample family %02d', $index + 1), 'holder_user_id' => $holder['user']], [
                'max_members_snapshot' => $maxMembers, 'holder_member_id' => $holderRow,
            ]);
            for ($a = 0; $a < $adults; $a++) {
                $this->ensure($tally, 'family_members', ['family_group_id' => $family, 'person_id' => $persons[$next + $a]['person'], 'left_at' => null], [
                    ...($a === 0 ? ['id' => $holderRow] : []),
                    'member_role' => $a === 0 ? 'holder' : 'adult', 'relationship' => $a === 0 ? null : 'relative', 'can_manage_dependants' => true, 'joined_at' => $now,
                ]);
            }
            for ($d = 0; $d < $dependants; $d++) {
                $child++;
                $sex = $child % 2 === 0 ? 'male' : 'female';
                $personId = $this->ensure($tally, 'persons', [
                    'display_name' => sprintf('%s %s (child %02d)', $faker->firstName($sex), $faker->lastName(), $child), 'user_id' => null, 'is_sample' => true,
                ], [
                    'birth_date' => DhakaTime::toDhaka($now)->subYears(2 + $child % 14)->subDays(10)->toDateString(), 'sex' => $sex,
                    'upazila_id' => $upazilas[$child % count($upazilas)], 'preferred_language' => 'bn', 'completeness_pct' => 40, 'created_by' => $holder['user'],
                ]);
                $this->ensure($tally, 'family_members', ['family_group_id' => $family, 'person_id' => $personId, 'left_at' => null], [
                    'member_role' => 'dependant', 'relationship' => 'child', 'can_manage_dependants' => false, 'joined_at' => $now,
                ]);
            }
            $next += $adults;
        }

        // One more caregiver: the first patient outside the families looks after the next one.
        $this->ensure($tally, 'caregiver_links', ['person_id' => $persons[$next + 1]['person'], 'caregiver_user_id' => $persons[$next]['user'], 'status' => 'active'], [
            'invited_by' => $persons[$next + 1]['user'], 'accepted_at' => $now,
        ]);
    }

    protected function remove(SampleTally $tally): void
    {
        $users = DB::table('users')->where('is_sample', true)
            ->where(fn (Builder $q) => $q->where('email', 'like', 'doctor-%@sample.dorodi.invalid')->orWhere('email', 'like', 'patient-%@sample.dorodi.invalid'))
            ->pluck('id')->all();

        $this->removeDoctors($tally, $users);

        $persons = DB::table('persons')->whereIn('user_id', $users)->pluck('id')
            ->merge(DB::table('persons')->whereNull('user_id')->where('is_sample', true)->whereIn('created_by', $users)->pluck('id'))->all();
        $groups = DB::table('family_groups')->whereIn('holder_user_id', $users)->pluck('id')->all();
        $this->delete($tally, 'caregiver_links', fn (Builder $q) => $q->whereIn('person_id', $persons)->orWhereIn('caregiver_user_id', $users));
        $this->delete($tally, 'family_members', fn (Builder $q) => $q->whereIn('family_group_id', $groups));
        $this->delete($tally, 'family_groups', fn (Builder $q) => $q->whereIn('id', $groups));
        $this->delete($tally, 'persons', fn (Builder $q) => $q->whereIn('id', $persons));
        $this->delete($tally, 'user_roles', fn (Builder $q) => $q->whereIn('user_id', $users));
        $this->delete($tally, 'users', fn (Builder $q) => $q->whereIn('id', $users));
    }

    /** A sample user that cannot sign in (no phone, no PIN), with its one role; the name lives on its person or doctor row. */
    private function person(SampleTally $tally, string $email, string $kind, string $roleId): string
    {
        $userId = $this->ensure($tally, 'users', ['email' => $email, 'account_kind' => $kind], [
            'locale' => 'bn', 'status' => 'active', 'is_sample' => true,
        ]);
        $this->ensure($tally, 'user_roles', [
            'user_id' => $userId, 'role_id' => $roleId, 'scope_type' => null, 'scope_id' => null, 'revoked_at' => null,
        ], ['granted_by' => SystemActor::ID]);

        return $userId;
    }
}
