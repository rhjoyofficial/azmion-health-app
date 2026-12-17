<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Crypto\BlindIndex;
use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleTally;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The 14 role logins and the dependant (plan-WP-05 decision 23, R7, R15, R18; FR-FND-15), third in tag order (R16:
 * they need the specialities and the sample lab). 14 logins + the dependant cover all 15 roles: DEP has no login
 * (spec/03 section 2).
 *
 * - Every login: is_sample, a phone in the fixed block +88013000000NN (NN = 01 to 14) through the blind index, an
 *   RFC 2606 e-mail <code>@sample.dorodi.invalid, the PIN and the starter-kit password from the environment
 *   (decision 24; stored only as hashes), two-step method `pin` on, one active role row (ADM also holds ML, CR-02).
 *   Nothing is ever sent to these phones (sample mode shows codes on the log screen only, K6; R15 carries the rule
 *   "no SMS, push or e-mail to an is_sample user" to WP-07 and WP-15).
 * - PAT holds the family "Sample family" (FAD adult, DEP a child of 6 with no login); CG is PAT's active caregiver;
 *   DOC, DUT and SUP are approved bookable doctors; DUT and SUP are on an instant GP shift covering the seed day
 *   (Dhaka); PU manages the sample lab.
 * - The logins file storage/app/private/sample/logins.md (git-ignored) lists role, phone, e-mail and the secrets; the
 *   run records its path only.
 * - Reset (R8): a login that authored a published rule set (the sample ADM) cannot be deleted; it is kept, locked and
 *   without roles, and the next seed opens it again.
 */
final class LoginsSample extends SamplePart
{
    /** code => account kind, in phone order (NN = position + 1). */
    public const array LOGINS = [
        'PAT' => 'patient', 'FAD' => 'patient', 'CG' => 'patient',
        'DOC' => 'doctor', 'DUT' => 'doctor', 'SUP' => 'doctor',
        'HW' => 'staff', 'PU' => 'partner',
        'OPS' => 'staff', 'FIN' => 'staff', 'CE' => 'staff', 'ML' => 'staff', 'ADM' => 'staff', 'APR' => 'staff',
    ];

    /** code => [BMDC number, specialities (first is primary), sex] */
    public const array DOCTORS = [
        'DOC' => ['SAMPLE-0001', ['general-practice', 'internal-medicine'], 'female'],
        'DUT' => ['SAMPLE-0002', ['general-practice'], 'male'],
        'SUP' => ['SAMPLE-0003', ['general-practice'], 'female'],
    ];

    public const string FAMILY = 'Sample family';

    public const string DEPENDANT = 'Sample DEP (child)';

    public const string LOGINS_FILE = 'sample/logins.md';

    public static function email(string $code): string
    {
        return strtolower($code).'@sample.dorodi.invalid';
    }

    public static function phone(string $code): string
    {
        $position = array_search($code, array_keys(self::LOGINS), true);

        return sprintf('+88013000000%02d', (int) $position + 1);
    }

    protected function write(SampleTally $tally): void
    {
        [$pin, $password] = $this->secrets();
        $now = $this->clock->now();
        $today = DhakaTime::date($now);

        $users = [];
        foreach (self::LOGINS as $code => $kind) {
            $users[$code] = $this->login($tally, $code, $kind, $pin, $password);
        }
        $this->grant($tally, $users['ADM'], 'ML');

        // Patients: PAT, FAD, CG and the dependant in PAT's family.
        $upazila = self::upazilas()['Barguna Sadar'];
        /** @var array<string, string> $persons */
        $persons = [];
        foreach (['PAT' => ['1988-04-12', 'female', 'B+'], 'FAD' => ['1985-09-30', 'male', 'O+'], 'CG' => ['1979-01-20', 'female', 'A+']] as $code => [$born, $sex, $blood]) {
            $persons[$code] = $this->ensure($tally, 'persons', ['user_id' => $users[$code]], [
                'display_name' => "Sample {$code}", 'birth_date' => $born, 'sex' => $sex, 'upazila_id' => $upazila,
                'preferred_language' => 'bn', 'blood_group' => $blood, 'completeness_pct' => 80, 'created_by' => $users[$code], 'is_sample' => true,
            ]);
        }
        $dependant = $this->ensure($tally, 'persons', ['display_name' => self::DEPENDANT, 'user_id' => null, 'is_sample' => true], [
            // Six at the seed date (Dhaka): born six years and one month earlier.
            'birth_date' => DhakaTime::toDhaka($now)->subYears(6)->subMonth()->toDateString(), 'sex' => 'male', 'upazila_id' => $upazila,
            'preferred_language' => 'bn', 'completeness_pct' => 40, 'created_by' => $users['PAT'],
        ]);

        $family = $this->ensure($tally, 'family_groups', ['name' => self::FAMILY, 'holder_user_id' => $users['PAT']], [
            'max_members_snapshot' => app(SettingsService::class)->int('family.max_members'),
        ]);
        foreach ([[$persons['PAT'], 'holder', null, true], [$persons['FAD'], 'adult', 'spouse', true], [$dependant, 'dependant', 'child', false]] as [$personId, $role, $relationship, $manage]) {
            $this->ensure($tally, 'family_members', ['family_group_id' => $family, 'person_id' => $personId, 'left_at' => null], [
                'member_role' => $role, 'relationship' => $relationship, 'can_manage_dependants' => $manage, 'joined_at' => $now,
            ]);
        }
        $this->ensure($tally, 'caregiver_links', ['person_id' => $persons['PAT'], 'caregiver_user_id' => $users['CG'], 'status' => 'active'], [
            'invited_by' => $users['PAT'], 'accepted_at' => $now,
        ]);

        // Doctors, and the duty shift of the seed day.
        /** @var array<string, string> $doctors */
        $doctors = [];
        foreach (self::DOCTORS as $code => [$bmdc, $specialities, $sex]) {
            $doctors[$code] = $this->doctor($tally, $users[$code], $bmdc, "Dr. Sample {$code}", $sex, $specialities, $today, 365);
        }
        $shift = $this->ensure($tally, 'duty_shifts', [
            'kind' => 'instant_gp', 'speciality_id' => null, 'starts_at' => DhakaTime::dayStart($today), 'ends_at' => DhakaTime::dayEnd($today),
            'created_by' => SystemActor::ID,
        ], ['rate_setting_key' => 'shifts.rate.instant_gp_hour_taka', 'status' => 'active']);
        foreach (['DUT' => 'duty_doctor', 'SUP' => 'supervisor'] as $code => $role) {
            $this->ensure($tally, 'duty_shift_members', ['duty_shift_id' => $shift, 'doctor_id' => $doctors[$code]], ['role' => $role, 'availability' => 'available']);
        }

        // PU: the scoped role first, then the partner user row it mirrors (R17).
        $lab = DB::table('partners')->where('name', PartnerSample::PU_LAB)->where('is_sample', true)->value('id');
        if (! is_string($lab)) {
            throw new RuntimeException('LoginsSample needs the sample lab: PartnerSample must run first.');
        }
        DB::table('user_roles')->where('user_id', $users['PU'])->whereNull('revoked_at')->whereNull('scope_type')->delete();
        $this->grant($tally, $users['PU'], 'PU', $lab);
        $this->ensure($tally, 'partner_users', ['partner_id' => $lab, 'user_id' => $users['PU'], 'revoked_at' => null], ['role' => 'manager']);

        $this->writeLoginsFile($tally, $pin, $password);
    }

    protected function remove(SampleTally $tally): void
    {
        $users = DB::table('users')->where('is_sample', true)->whereIn('email', array_map(self::email(...), array_keys(self::LOGINS)))->pluck('id')->all();
        // R8: the author of a published rule set is kept (locked, no roles).
        $kept = DB::table('rule_sets')->get(['created_by', 'reviewed_by', 'published_by'])
            ->flatMap(fn (object $set): array => [$set->created_by, $set->reviewed_by, $set->published_by])
            ->filter()->unique()->intersect($users)->values()->all();
        $removed = array_values(array_diff($users, $kept));

        $this->removeDoctors($tally, $users);

        $persons = DB::table('persons')->whereIn('user_id', $users)->pluck('id')
            ->merge(DB::table('persons')->where('display_name', self::DEPENDANT)->where('is_sample', true)->whereNull('user_id')->pluck('id'))->all();
        $groups = DB::table('family_groups')->whereIn('holder_user_id', $users)->pluck('id')->all();
        $this->delete($tally, 'caregiver_links', fn (Builder $q) => $q->whereIn('person_id', $persons)->orWhereIn('caregiver_user_id', $users));
        $this->delete($tally, 'family_members', fn (Builder $q) => $q->whereIn('family_group_id', $groups));
        $this->delete($tally, 'family_groups', fn (Builder $q) => $q->whereIn('id', $groups));
        $this->delete($tally, 'persons', fn (Builder $q) => $q->whereIn('id', $persons));

        // A partner user is revoked before it may be deleted (its mirror role is revoked with it, R17).
        DB::table('partner_users')->whereIn('user_id', $users)->whereNull('revoked_at')
            ->update(['revoked_at' => DB::raw('greatest(now(), created_at)')]);
        $this->delete($tally, 'partner_users', fn (Builder $q) => $q->whereIn('user_id', $users));
        $this->delete($tally, 'user_roles', fn (Builder $q) => $q->whereIn('user_id', $users));
        $this->delete($tally, 'user_two_factor', fn (Builder $q) => $q->whereIn('user_id', $removed));
        $this->delete($tally, 'users', fn (Builder $q) => $q->whereIn('id', $removed));
        DB::table('users')->whereIn('id', $kept)->update(['status' => 'locked']);

        Storage::disk('local')->delete(self::LOGINS_FILE);
    }

    /** @return array{0: string, 1: string} the PIN and the password, refused when missing or malformed */
    private function secrets(): array
    {
        $pin = config('core.sample.login_pin');
        $password = config('core.sample.login_password');
        $where = 'set it in apps/server/.env (pwsh scripts/setup-local.ps1 generates it)';

        if (! is_string($pin) || preg_match('/^\d{6}$/', $pin) !== 1) {
            throw new RuntimeException("SAMPLE_LOGIN_PIN is missing or not 6 digits: {$where}.");
        }
        if (! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException("SAMPLE_LOGIN_PASSWORD is missing or shorter than 12 characters: {$where}.");
        }

        return [$pin, $password];
    }

    private function login(SampleTally $tally, string $code, string $kind, string $pin, string $password): string
    {
        $user = User::query()->where('email', self::email($code))->where('account_kind', $kind)->first();
        $isNew = $user === null;
        $user ??= new User;
        $phone = self::phone($code);
        $role = DB::table('roles')->where('code', $code)->value('name_en');

        $user->forceFill([
            'name' => 'Sample '.(is_string($role) ? $role : $code),
            'email' => self::email($code),
            'account_kind' => $kind,
            'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone),
            'locale' => 'bn',
            'two_factor_required' => true,
            'status' => 'active',
            'is_sample' => true,
        ]);
        if ($isNew) {
            $user->forceFill(['phone_enc' => $phone]);
        }
        // Re-hash only when the env value changed, so a second seed leaves the row as it was.
        if (! is_string($user->password) || ! Hash::check($password, $user->password)) {
            $user->forceFill(['password' => Hash::make($password)]);
        }
        if (! is_string($user->pin_hash) || ! Hash::check($pin, $user->pin_hash)) {
            $user->forceFill(['pin_hash' => Hash::make($pin)]);
        }
        $user->save();
        if ($isNew) {
            $tally->add('users', 1);
        }
        $id = (string) $user->getKey();

        $this->ensure($tally, 'user_two_factor', ['user_id' => $id], ['method' => 'pin', 'enabled' => true]);
        if ($code !== 'PU') {
            $this->grant($tally, $id, $code);
        }

        return $id;
    }

    private function grant(SampleTally $tally, string $userId, string $code, ?string $partnerId = null): void
    {
        $roleId = DB::table('roles')->where('code', $code)->value('id');
        $this->ensure($tally, 'user_roles', [
            'user_id' => $userId, 'role_id' => $roleId, 'scope_type' => $partnerId === null ? null : 'partner', 'scope_id' => $partnerId, 'revoked_at' => null,
        ], ['granted_by' => SystemActor::ID]);
    }

    private function writeLoginsFile(SampleTally $tally, string $pin, string $password): void
    {
        $lines = [
            '# Dorodi sample logins (local and testing only)',
            '',
            'Written by `php artisan sample:seed`. Git-ignored: never copy it into git, a chat or a document.',
            'Every login uses the same PIN and password from apps/server/.env (SAMPLE_LOGIN_PIN, SAMPLE_LOGIN_PASSWORD).',
            'The phones are a fixed sample block: nothing is ever sent to them; sign-in codes show on the log screen.',
            '',
            '| Role | Kind | Phone | Email | PIN | Password |',
            '|---|---|---|---|---|---|',
        ];
        foreach (self::LOGINS as $code => $kind) {
            $extra = $code === 'ADM' ? ' (also ML)' : '';
            $lines[] = sprintf('| %s | %s%s | %s | %s | %s | %s |', $code, $kind, $extra, self::phone($code), self::email($code), $pin, $password);
        }
        $lines[] = '';
        $lines[] = 'DEP (dependant) has no login: the child "'.self::DEPENDANT.'" in "'.self::FAMILY.'", managed by PAT and FAD.';

        Storage::disk('local')->put(self::LOGINS_FILE, implode("\n", $lines)."\n");
        $tally->setLoginsFile('storage/app/private/'.self::LOGINS_FILE);
    }
}
