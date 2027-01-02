<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Crypto\BlindIndex;
use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleTally;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\PinPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The 14 role logins and the dependant (plan-WP-05 decision 23, R7, R15, R18; FR-FND-15), third in tag order (R16:
 * they need the specialities and the sample lab). 14 logins + the dependant cover all 15 roles: DEP has no login
 * (spec/03 section 2).
 *
 * - Every login: is_sample, a phone in the fixed block +88013000000NN (NN = 01 to 14) through the blind index, an
 *   RFC 2606 e-mail <code>@sample.dorodi.invalid, the PIN from the environment (decision 24) hashed by the real
 *   PinHasher (plan-WP-07 decision 41), two-step method `pin` on, one active role row (ADM also holds ML, CR-02; PAT
 *   also FAD, the head of a family).
 *   No password: nobody signs in with one (plan-WP-07 decision 3).
 *   Nothing is ever sent to these phones (sample mode shows codes on the log screen only, K6; R15 carries the rule
 *   "no SMS, push or e-mail to an is_sample user" to WP-07 and WP-15).
 * - PAT holds the family "Sample family" (FAD adult, DEP a child of 6 with no login), so PAT has the role FAD beside PAT, as
 *   SyncPatientSideRoles gives it. CG looks after two people: PAT, with every tick, agreed to on the text of today; and FAD, with
 *   booking and paying only, agreed to on version 1 of the text, which does not name the form for the doctor (plan-WP-08 decision
 *   48), so that both sides of `form_not_agreed` can be seen.
 *   DOC, DUT and SUP are approved bookable doctors; DUT and SUP are on an instant GP shift covering the seed day
 *   (Dhaka); PU manages the sample lab.
 * - The logins file storage/app/private/sample/logins.md (git-ignored) lists role, kind, the full sample phone, the
 *   page to sign in at and where the PIN and the code are; never the PIN itself (plan-WP-07 R27). The run records
 *   its path only.
 * - Reset (R8): a login that authored a published rule set (the sample ADM) cannot be deleted; it is kept, locked and
 *   without roles, and the next seed opens it again. The same holds for a login that wrote, through a WP-09 screen,
 *   a CMS version, a setting change or a rule set contribution (rows a reset never removes).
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

    /** @var list<string> the tables of doctors, the roster and fees in which a staff login leaves its name */
    private const array DOCTOR_TABLES = [
        'doctors', 'doctor_status_history', 'doctor_approval_reviews', 'doctor_consent_records', 'doctor_credentials', 'schedule_exceptions',
        'duty_shifts', 'duty_status_events', 'duty_shift_swap_requests', 'doctor_fee_offers', 'fee_schedules',
    ];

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
        $pin = $this->pin();
        $now = $this->clock->now();
        $today = DhakaTime::date($now);

        $users = [];
        foreach (self::LOGINS as $code => $kind) {
            $users[$code] = $this->login($tally, $code, $kind, $pin);
        }
        $this->grant($tally, $users['ADM'], 'ML');
        // Whoever is on duty or leads a shift is an approved doctor first: ApproveDoctor gives that role, the other one comes on top.
        $this->grant($tally, $users['DUT'], 'DOC');
        $this->grant($tally, $users['SUP'], 'DOC');
        // The head of a family with other members in it: SyncPatientSideRoles gives this role to a real one.
        $this->grant($tally, $users['PAT'], 'FAD');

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
        // plan-WP-07 decision 41: the patient logins have signed up, so the consent gate lets them in (both sign-up
        // ticks on the current documents). consent_records is append-only evidence: a reset keeps it (remove()).
        foreach (['PAT', 'FAD', 'CG'] as $code) {
            $this->signUpConsent($tally, $users[$code], $persons[$code], $now);
        }
        $dependant = $this->ensure($tally, 'persons', ['display_name' => self::DEPENDANT, 'user_id' => null, 'is_sample' => true], [
            // Six at the seed date (Dhaka): born six years and one month earlier.
            'birth_date' => DhakaTime::toDhaka($now)->subYears(6)->subMonth()->toDateString(), 'sex' => 'male', 'upazila_id' => $upazila,
            'preferred_language' => 'bn', 'completeness_pct' => 40, 'created_by' => $users['PAT'],
        ]);
        // The parent answered for the child, as AddDependant asks: nobody is booked for without it.
        $this->signUpConsent($tally, $users['PAT'], $dependant, $now, 'dependant');

        // plan-WP-08 decision 12: the group points at PAT's holder member row (a deferred FK: the row follows the group
        // in this transaction), and the database takes holder_user_id from that row's login.
        $holderRow = (string) Str::uuid7();
        $family = $this->ensure($tally, 'family_groups', ['name' => self::FAMILY, 'holder_user_id' => $users['PAT']], [
            'max_members_snapshot' => app(SettingsService::class)->int('family.max_members'), 'holder_member_id' => $holderRow,
        ]);
        foreach ([[$persons['PAT'], 'holder', null, true], [$persons['FAD'], 'adult', 'spouse', true], [$dependant, 'dependant', 'son', false]] as [$personId, $role, $relationship, $manage]) {
            $this->ensure($tally, 'family_members', ['family_group_id' => $family, 'person_id' => $personId, 'left_at' => null], [
                ...($role === 'holder' ? ['id' => $holderRow] : []),
                'member_role' => $role, 'relationship' => $relationship, 'can_manage_dependants' => $manage, 'joined_at' => $now,
            ]);
        }
        $this->caregiver($tally, $users['PAT'], $persons['PAT'], $users['CG'], app(CaregiverLinks::class)->offered(), 2, $now);
        $this->caregiver($tally, $users['FAD'], $persons['FAD'], $users['CG'], [Scope::Bookings->value, Scope::Payments->value, Scope::ConsultOnBehalf->value], 1, $now);

        // Doctors, and the duty shift of the seed day; on a later day only when DUT and SUP have no consult that day.
        /** @var array<string, string> $doctors */
        $doctors = [];
        foreach (self::DOCTORS as $code => [$bmdc, $specialities, $sex]) {
            $doctors[$code] = $this->doctor($tally, $users[$code], $bmdc, "Dr. Sample {$code}", $sex, $specialities, $today, 365);
        }
        if (! $this->hasTakenTime([$doctors['DUT'], $doctors['SUP']], DhakaTime::dayStart($today), DhakaTime::dayEnd($today))) {
            $this->makeRoom($today);
            $shift = $this->ensure($tally, 'duty_shifts', [
                'kind' => 'instant_gp', 'speciality_id' => null, 'starts_at' => DhakaTime::dayStart($today), 'ends_at' => DhakaTime::dayEnd($today),
                'created_by' => SystemActor::ID,
            ], [
                'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka', 'status' => 'active',
                'published_at' => DhakaTime::dayStart($today), 'published_by' => SystemActor::ID,
            ]);
            foreach (['DUT' => 'duty_doctor', 'SUP' => 'supervisor'] as $code => $role) {
                $this->ensure($tally, 'duty_shift_members', ['duty_shift_id' => $shift, 'doctor_id' => $doctors[$code]], ['role' => $role, 'availability' => 'available']);
            }
        }

        // PU: the scoped role first, then the partner user row it mirrors (R17).
        $lab = DB::table('partners')->where('name', PartnerSample::PU_LAB)->where('is_sample', true)->value('id');
        if (! is_string($lab)) {
            throw new RuntimeException('LoginsSample needs the sample lab: PartnerSample must run first.');
        }
        DB::table('user_roles')->where('user_id', $users['PU'])->whereNull('revoked_at')->whereNull('scope_type')->delete();
        $this->grant($tally, $users['PU'], 'PU', $lab);
        $this->ensure($tally, 'partner_users', ['partner_id' => $lab, 'user_id' => $users['PU'], 'revoked_at' => null], ['role' => 'manager']);

        $this->writeLoginsFile($tally);
    }

    /**
     * The shift of the seed day lasts the whole day, and a doctor has one shift at a time: a shift PeopleSample planned for this
     * day on an earlier seed goes first, with its swap request. One in which somebody was on duty stays: its history may not go.
     */
    private function makeRoom(string $today): void
    {
        $shifts = DB::table('duty_shifts')->where('created_by', SystemActor::ID)->where('kind', 'instant_gp')
            ->where('starts_at', '>', DhakaTime::dayStart($today))->where('starts_at', '<', DhakaTime::dayEnd($today))
            ->whereNotExists(fn (Builder $events) => $events->from('duty_status_events as e')->join('duty_shift_members as m', 'm.id', '=', 'e.duty_shift_member_id')
                ->whereColumn('m.duty_shift_id', 'duty_shifts.id'))
            ->pluck('id')->all();
        DB::table('duty_shift_swap_requests')->whereIn('duty_shift_id', $shifts)->delete();
        DB::table('duty_shift_members')->whereIn('duty_shift_id', $shifts)->delete();
        DB::table('duty_shifts')->whereIn('id', $shifts)->delete();
    }

    protected function remove(SampleTally $tally): void
    {
        $users = array_map(strval(...), array_values(DB::table('users')->where('is_sample', true)->whereIn('email', array_map(self::email(...), array_keys(self::LOGINS)))->pluck('id')->all()));
        // First, so that only the doctor rows, shifts and fees that stay can still name a login (staffBesideDoctors()).
        $this->removeDoctors($tally, $users);
        // R8: the author of a published rule set is kept (locked, no roles).
        $kept = DB::table('rule_sets')->get(['created_by', 'reviewed_by', 'published_by'])
            ->flatMap(fn (object $set): array => [$set->created_by, $set->reviewed_by, $set->published_by])
            ->filter()->unique()->intersect($users)->values()->all();
        $persons = DB::table('persons')->whereIn('user_id', $users)->pluck('id')
            ->merge(DB::table('persons')->where('display_name', self::DEPENDANT)->where('is_sample', true)->whereNull('user_id')->pluck('id'))->all();
        // plan-WP-07 decision 41: consent_records is append-only evidence, so a profile it names is kept with its login
        // and the login that gave it (locked, no role), like the R8 author; the next seed opens them again.
        $consented = DB::table('consent_records')->whereIn('person_id', $persons)->distinct()->pluck('person_id')->all();
        // R8 carried to the WP-09 screens (step 6 round trip): a login that wrote a row a reset never removes is kept
        // the same way. A CMS version (the sample's own entries are written by the system actor and AdminSample has
        // removed them by now), a setting change (append-only) and the level it wrote, a rule set contribution (the
        // list only grows while its version exists; RuleDataSample has removed the sample's own drafts by now).
        $authors = DB::table('cms_entry_versions')->whereIn('edited_by', $users)->distinct()->pluck('edited_by')
            ->merge(DB::table('setting_changes')->whereIn('changed_by', $users)->distinct()->pluck('changed_by'))
            ->merge(DB::table('settings')->whereIn('updated_by', $users)->distinct()->pluck('updated_by'))
            ->merge(DB::table('rule_set_contributors')->whereIn('user_id', $users)->distinct()->pluck('user_id'))
            // Who asked for another limit of the money and who agreed (plan-WP-13 decision 47); the other requests went with their payer.
            ->merge(DB::table('money_approvals')->whereIn('requested_by', $users)->distinct()->pluck('requested_by'))
            ->merge(DB::table('money_approvals')->whereIn('decided_by', $users)->distinct()->pluck('decided_by'))
            // Who booked an entry (the books are never emptied), and who acted on the wallet or the payout hold of somebody real.
            ->merge(DB::table('journal_entries')->whereIn('created_by', $users)->distinct()->pluck('created_by'))
            ->merge(DB::table('wallet_adjustments')->whereIn('made_by', $users)->distinct()->pluck('made_by'))
            ->merge(DB::table('wallet_adjustments')->whereIn('agreed_by', $users)->distinct()->pluck('agreed_by'))
            ->merge(DB::table('payout_holds')->whereIn('opened_by', $users)->distinct()->pluck('opened_by'))
            ->merge(DB::table('payout_holds')->whereIn('lifted_by', $users)->distinct()->pluck('lifted_by'))
            // Who decided about the withdrawal of a real doctor, made or approved a batch, marked an item, or read a file of the real bank.
            ->merge(DB::table('withdrawal_requests')->whereIn('decided_by', $users)->distinct()->pluck('decided_by'))
            ->merge(DB::table('payout_runs')->whereIn('created_by', $users)->distinct()->pluck('created_by'))
            ->merge(DB::table('payout_runs')->whereIn('approved_by', $users)->distinct()->pluck('approved_by'))
            ->merge(DB::table('payout_items')->whereIn('marked_by', $users)->distinct()->pluck('marked_by'))
            ->merge(DB::table('settlement_imports')->whereIn('imported_by', $users)->distinct()->pluck('imported_by'));
        $kept = collect($kept)
            ->merge(DB::table('persons')->whereIn('id', $consented)->whereNotNull('user_id')->pluck('user_id'))
            ->merge(DB::table('consent_records')->whereIn('person_id', $persons)->pluck('given_by_user_id'))
            ->merge($authors)
            ->merge($this->staffBesideDoctors($users))
            ->unique()->intersect($users)->values()->all();
        $removed = array_values(array_diff($users, $kept));

        $groups = DB::table('family_groups')->whereIn('holder_user_id', $users)->pluck('id')->all();
        $ofLinks = fn (Builder $q): Builder => $q->whereIn('person_id', $persons)->orWhereIn('caregiver_user_id', $users);
        $this->delete($tally, 'access_grants', fn (Builder $q) => $q->whereIn('person_id', $persons)
            ->orWhereIn('caregiver_link_id', $ofLinks(DB::table('caregiver_links'))->pluck('id')->all()));
        $this->delete($tally, 'caregiver_links', $ofLinks);
        $this->delete($tally, 'family_members', fn (Builder $q) => $q->whereIn('family_group_id', $groups));
        $this->delete($tally, 'family_groups', fn (Builder $q) => $q->whereIn('id', $groups));
        $this->delete($tally, 'persons', fn (Builder $q) => $q->whereIn('id', array_diff($persons, $consented)));

        // A partner user is revoked before it may be deleted (its mirror role is revoked with it, R17).
        DB::table('partner_users')->whereIn('user_id', $users)->whereNull('revoked_at')
            ->update(['revoked_at' => DB::raw('greatest(now(), created_at)')]);
        $this->delete($tally, 'partner_users', fn (Builder $q) => $q->whereIn('user_id', $users));
        $this->delete($tally, 'user_roles', fn (Builder $q) => $q->whereIn('user_id', $users));
        $this->delete($tally, 'user_two_factor', fn (Builder $q) => $q->whereIn('user_id', $removed));
        // The sign-in history of a removed login (auth_events refuse an UPDATE, not a DELETE; sample rows only).
        $this->delete($tally, 'auth_events', fn (Builder $q) => $q->whereIn('user_id', $removed));
        $this->delete($tally, 'users', fn (Builder $q) => $q->whereIn('id', $removed));
        DB::table('users')->whereIn('id', $kept)->update(['status' => 'locked']);

        Storage::disk('local')->delete(self::LOGINS_FILE);
    }

    /**
     * The logins that stand beside a doctor, a shift or a fee this reset leaves alone: who approved a real doctor, planned a
     * shift with one, or set a fee (plan-WP-11, lead decision R6 point 6). The database keeps such a login (RESTRICT), so
     * the columns are asked from the database and a new one is never forgotten.
     *
     * @param  list<string>  $users
     * @return list<string>
     */
    private function staffBesideDoctors(array $users): array
    {
        $columns = DB::select(
            "SELECT c.conrelid::regclass::text AS name, a.attname AS col FROM pg_constraint c
               JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
              WHERE c.contype = 'f' AND c.confrelid = 'users'::regclass AND c.conrelid = ANY (?::regclass[]) ORDER BY 1, 2",
            ['{'.implode(',', self::DOCTOR_TABLES).'}'],
        );
        $named = [];
        foreach ($columns as $column) {
            array_push($named, ...DB::table($column->name)->whereIn($column->col, $users)->distinct()->pluck($column->col)->all());
        }

        return $named;
    }

    /**
     * A live link with its ticks and the consent it was agreed to on, as AcceptInvitation leaves it. An open link stays as it is.
     *
     * @param  list<string>  $scopes
     * @param  int  $version  the version of the text `caregiver_link`; an earlier one is retired by now and still evidence
     */
    private function caregiver(SampleTally $tally, string $grantorId, string $personId, string $caregiverId, array $scopes, int $version, CarbonImmutable $now): void
    {
        $key = ['person_id' => $personId, 'caregiver_user_id' => $caregiverId, 'status' => 'active'];
        if (DB::table('caregiver_links')->where($key)->exists()) {
            return;
        }
        $linkId = $this->ensure($tally, 'caregiver_links', $key, ['invited_by' => $grantorId, 'accepted_at' => $now]);
        app(CaregiverLinks::class)->open(User::query()->findOrFail($grantorId), CaregiverLink::query()->findOrFail($linkId), $scopes);
        $tally->add('access_grants', DB::table('access_grants')->where('caregiver_link_id', $linkId)->count());

        $text = DB::table('consent_documents')->where('key', 'caregiver_link')->where('version', $version)->where('locale', 'bn')->value('id')
            ?? throw new RuntimeException("LoginsSample needs version {$version} of the caregiver text: db:seed must run first.");
        DB::table('consent_records')->insert([
            'person_id' => $personId, 'given_by_user_id' => $grantorId, 'method' => 'in_app_tick', 'consent_document_id' => $text, 'action' => 'given',
            'context' => 'caregiver_link', 'target_type' => 'caregiver_link', 'target_id' => $linkId, 'recorded_at' => $now->format('Y-m-d H:i:s.uP'),
        ]);
        $tally->add('consent_records', 1);
    }

    /** Consent of a sample patient, or of the parent for the child, on the current documents, once: none when it is current. */
    private function signUpConsent(SampleTally $tally, string $userId, string $personId, CarbonImmutable $now, string $context = 'signup'): void
    {
        $status = app(ConsentStatus::class);
        if ($status->isCurrentFor($personId)) {
            return;
        }
        foreach ($status->current(User::query()->findOrFail($userId)->locale) as $document) {
            DB::table('consent_records')->insert([
                'person_id' => $personId, 'given_by_user_id' => $userId, 'method' => 'in_app_tick',
                'consent_document_id' => $document->getKey(), 'action' => 'given', 'context' => $context,
                'recorded_at' => $now->format('Y-m-d H:i:s.uP'),
            ]);
            $tally->add('consent_records', 1);
        }
    }

    /** The sample PIN, refused when missing or when the PIN rules refuse it (plan-WP-07 decision 10, R27). */
    private function pin(): string
    {
        $pin = config('core.sample.login_pin');
        $where = 'set it in apps/server/.env (pwsh scripts/setup-local.ps1 generates one the PIN rules accept)';

        if (! is_string($pin) || PinPolicy::problem($pin) === PinPolicy::FORMAT) {
            throw new RuntimeException("SAMPLE_LOGIN_PIN is missing or not 6 digits: {$where}.");
        }
        if (! PinPolicy::accepts($pin)) {
            throw new RuntimeException("SAMPLE_LOGIN_PIN is too easy to guess: {$where}.");
        }

        return $pin;
    }

    private function login(SampleTally $tally, string $code, string $kind, string $pin): string
    {
        $user = User::query()->where('email', self::email($code))->where('account_kind', $kind)->first();
        $isNew = $user === null;
        $user ??= new User;
        $phone = self::phone($code);

        $user->forceFill([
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
        // The PIN hash is keyed by the user id (decision 11), so a new login gets its id first. Re-hash only when the
        // env value changed, so a second seed leaves the row as it was.
        if ($isNew) {
            $user->forceFill(['id' => $user->newUniqueId()]);
        }
        $hasher = app(PinHasher::class);
        if (! $hasher->check((string) $user->getKey(), $pin, $user->pin_hash)) {
            $user->forceFill(['pin_hash' => $hasher->make((string) $user->getKey(), $pin)]);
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

    /** Where each kind signs in (plan-WP-07 decision 24): HW and PU use the admin panel (lite layout after sign-in). */
    public static function signInUrl(string $kind): string
    {
        return match ($kind) {
            'patient' => '/app/sign-in',
            'doctor' => '/console/sign-in',
            default => '/admin/sign-in',
        };
    }

    private function writeLoginsFile(SampleTally $tally): void
    {
        $lines = [
            '# Dorodi sample logins (local and testing only)',
            '',
            'Written by `php artisan sample:seed`. Git-ignored: never copy it into git, a chat or a document.',
            'Sign in with the phone below, then the 6-digit code, then the PIN.',
            'PIN: SAMPLE_LOGIN_PIN in apps/server/.env (the same for every login).',
            'code: see /dev/messages (the phones are a fixed sample block: nothing is ever sent to them).',
            '',
            '| Role | Kind | Phone | Sign in at | Second step |',
            '|---|---|---|---|---|',
        ];
        foreach (self::LOGINS as $code => $kind) {
            $extra = $code === 'ADM' ? ' (also ML)' : '';
            $lines[] = sprintf('| %s | %s%s | %s | %s | PIN |', $code, $kind, $extra, self::phone($code), self::signInUrl($kind));
        }
        $lines[] = '';
        $lines[] = 'DEP (dependant) has no login: the child "'.self::DEPENDANT.'" in "'.self::FAMILY.'", managed by PAT and FAD.';

        Storage::disk('local')->put(self::LOGINS_FILE, implode("\n", $lines)."\n");
        $tally->setLoginsFile('storage/app/private/'.self::LOGINS_FILE);
    }
}
