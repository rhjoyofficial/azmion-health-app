<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Admin;

use App\Core\Audit\AuditTrailReader;
use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Phone\BdPhone;
use App\Core\Time\DhakaTime;
use App\Core\Ui\RecordHistoryPage;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\Support\SignOutPatientDevices;
use App\Modules\Accounts\Http\Requests\AccountSearchRequest;
use App\Modules\Accounts\Http\Requests\WrittenReasonRequest;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\StaffLookupPage;
use App\Modules\Accounts\Support\StaffLookups;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-09, the patient account look-up of operations (plan-WP-08 decision 36; props: types/admin-pages.d.ts
 * AccountLookupPageProps). Who may call: the routes carry `accounts.patient_lookup` (lock and unlock their own keys),
 * on the admin surface.
 *
 * - The search is a POST with an exact phone and a written reason. It reads patient accounts only, in one query, and a
 *   number of any other account kind, or of nobody, goes the same way as a match: Support\StaffLookups writes the audit
 *   row and the count, and the answer is a 303 to a short-lived id of this session. No phone and no reason in a URL.
 * - The result page reads the account again on every GET and shows no clinical data and no write path into a family.
 * - The history (type `account`) opens only under a live look-up, never under a user id, and is logged and counted.
 * - Lock, unlock and sign-out act on patient accounts only (404 for any other kind, also for a caller who may not act:
 *   the kind is read after the permission), each with a written reason, and lead back to the look-up they came from.
 */
final class AccountLookupController
{
    /** The key of the page and of its menu item (decision 36: its own key, not foundation.users.lock). */
    public const string KEY = 'accounts.patient_lookup';

    /** The key of the queue of open number moves, which this page only links to (decision 37). */
    private const string MOVES_KEY = 'accounts.phone_move.approve';

    private const string FORM = '/admin/accounts';

    private const string QUEUE = '/admin/phone-moves';

    private const array OPEN_REQUESTS = ['received', 'in_progress', 'waiting_patient'];

    public function __construct(private readonly StaffLookups $lookups) {}

    public function index(Request $request): Response
    {
        return $this->page($request, false, null, null);
    }

    public function search(AccountSearchRequest $request): RedirectResponse
    {
        $hash = BlindIndex::of(BlindIndex::PHONE, $request->phone());
        // One query, the kind in it: another kind is never found first and dropped after (review RW8S3, L1).
        $account = User::query()->where('phone_hash', Bytea::literal($hash))->where('account_kind', 'patient')->first();
        // Asked on both branches, so a miss does the same work as a match.
        $person = Person::query()->where('user_id', $account->id ?? '00000000-0000-0000-0000-000000000000')->first();
        $id = $this->lookups->open($request, StaffLookupPage::Accounts, $account, $person, $request->reason());

        return new RedirectResponse(PublicUrl::to(self::FORM.'/lookups/'.$id), 303);
    }

    public function show(Request $request, string $lookup): Response|RedirectResponse
    {
        $found = $this->lookups->find($request, StaffLookupPage::Accounts, $lookup);
        if ($found === null) {
            return self::toForm();
        }
        $account = $found->userId === null ? null : User::query()->where('account_kind', 'patient')->find($found->userId);

        return $this->page($request, true, $account, $lookup);
    }

    public function history(Request $request, string $lookup, AuditTrailReader $trail, AccountDisplayName $names): Response|RedirectResponse
    {
        $found = $this->lookups->find($request, StaffLookupPage::Accounts, $lookup);
        if ($found === null) {
            return self::toForm();
        }
        if (! $found->found()) {
            abort(404);
        }
        // Reads the account kind again (404 unless patient) and writes the audit and access rows and the count.
        $account = $this->lookups->history($request, $found);

        return RecordHistoryPage::render('account', $this->name($account, $names), $trail->forModel($account, ListQuery::from($request)), self::FORM.'/lookups/'.$lookup);
    }

    public function lock(WrittenReasonRequest $request, string $user, LockAccount $lock): RedirectResponse
    {
        $lock->handle(self::actor($request), self::patient($user)->id, $request->reason());

        return self::done($request, 'admin_access.toast.locked');
    }

    public function unlock(WrittenReasonRequest $request, string $user, UnlockAccount $unlock): RedirectResponse
    {
        $unlock->handle(self::actor($request), self::patient($user)->id, $request->reason());

        return self::done($request, 'admin_access.toast.unlocked');
    }

    public function signOutAll(WrittenReasonRequest $request, string $user, SignOutPatientDevices $signOut): RedirectResponse
    {
        $signOut->handle(self::actor($request), self::patient($user)->id, $request->reason());

        return self::done($request, 'accounts.admin.toast.signed_out_all');
    }

    private function page(Request $request, bool $searched, ?User $account, ?string $lookup): Response
    {
        $actor = self::actor($request);

        return Inertia::render('admin/accounts/lookup', [
            'searched' => $searched,
            'account' => $account === null || $lookup === null ? null : $this->account($actor, $account, $lookup),
            'actions' => [
                'search' => PublicUrl::to(self::FORM.'/search'),
                'phoneMoves' => $actor->can(self::MOVES_KEY) ? PublicUrl::to(self::QUEUE) : null,
            ],
        ]);
    }

    /** @return array<string, mixed> LookedUpAccount */
    private function account(User $actor, User $account, string $lookup): array
    {
        $person = Person::query()->where('user_id', $account->id)->first();
        $phone = $account->phone_enc;
        $locked = $account->status === 'locked';
        $base = self::FORM.'/'.$account->id;

        return [
            'userId' => $account->id,
            'name' => $this->name($account, app(AccountDisplayName::class), $person),
            'phoneMasked' => is_string($phone) && $phone !== '' ? BdPhone::mask($phone) : '',
            'kind' => 'patient',
            'status' => $account->status,
            'createdAt' => DhakaTime::toDhaka($account->created_at)->toIso8601String(),
            'lastSignInAt' => $account->last_login_at === null ? null : DhakaTime::toDhaka($account->last_login_at)->toIso8601String(),
            'deviceCount' => DB::table('device_sessions')->where('user_id', $account->id)->whereNull('revoked_at')->count(),
            'openDataRequests' => DataRightsRequest::query()->whereIn('status', self::OPEN_REQUESTS)
                ->where(fn ($query) => $query->where('requested_by', $account->id)->when($person !== null, fn ($own) => $own->orWhere('person_id', $person?->id)))
                ->count(),
            'families' => $person === null ? [] : self::families($person),
            'actions' => [
                'lock' => ! $locked && $account->status === 'active' && $actor->can(PermissionKeys::USERS_LOCK) ? PublicUrl::to($base.'/lock') : null,
                'unlock' => $locked && $actor->can(PermissionKeys::USERS_UNLOCK) ? PublicUrl::to($base.'/unlock') : null,
                'signOutAll' => PublicUrl::to($base.'/sign-out-all'),
                'history' => PublicUrl::to(self::FORM.'/lookups/'.$lookup.'/history'),
            ],
        ];
    }

    /**
     * Every group the person is in now, with its members of now: names, roles, relationships and dates, read-only (R26).
     *
     * @return list<array{groupId: string, name: string, members: list<array{name: string, role: string, relationship: string|null, joinedAt: string}>}>
     */
    private static function families(Person $person): array
    {
        $groupIds = FamilyMember::query()->where('person_id', $person->id)->whereNull('left_at')->pluck('family_group_id')->all();
        if ($groupIds === []) {
            return [];
        }
        $rows = DB::table('family_members')
            ->join('family_groups', 'family_groups.id', '=', 'family_members.family_group_id')
            ->join('persons', 'persons.id', '=', 'family_members.person_id')
            ->whereIn('family_members.family_group_id', $groupIds)->whereNull('family_members.left_at')
            ->orderBy('family_members.family_group_id')
            ->orderByRaw("CASE family_members.member_role WHEN 'holder' THEN 0 WHEN 'adult' THEN 1 ELSE 2 END")
            ->orderBy('family_members.joined_at')->orderBy('family_members.id')
            ->get(['family_groups.id as group_id', 'family_groups.name as group_name', 'persons.display_name', 'family_members.member_role',
                'family_members.relationship', 'family_members.joined_at']);

        $families = [];
        foreach ($rows as $row) {
            $families[(string) $row->group_id] ??= ['groupId' => (string) $row->group_id, 'name' => (string) $row->group_name, 'members' => []];
            $families[(string) $row->group_id]['members'][] = [
                'name' => (string) $row->display_name,
                'role' => (string) $row->member_role,
                'relationship' => $row->relationship === null ? null : (string) $row->relationship,
                'joinedAt' => DhakaTime::toDhaka(CarbonImmutable::parse((string) $row->joined_at))->toIso8601String(),
            ];
        }

        return array_values($families);
    }

    /** The own profile's name; an account without a profile is named as every page names it (never the full phone). */
    private function name(User $account, AccountDisplayName $names, ?Person $person = null): string
    {
        $person ??= Person::query()->where('user_id', $account->id)->first();
        $name = trim((string) $person?->display_name);

        return $name !== '' ? $name : $names->for($account);
    }

    /** The patient account of this id: any other kind, and an unknown id, is not found on this page. */
    private static function patient(string $id): User
    {
        return User::query()->where('account_kind', 'patient')->findOrFail(strtolower($id));
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    /** One answer for a look-up that is unknown, past its time, of the other page or of another session. */
    private static function toForm(): RedirectResponse
    {
        return new RedirectResponse(PublicUrl::to(self::FORM), 303);
    }

    /** Back to the look-up the form was sent from, when the address it names is one; else to the empty form. */
    private static function done(Request $request, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);
        $from = (string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH);
        $path = preg_match('#\A'.preg_quote(self::FORM, '#').'/lookups/[A-Za-z0-9]{40}\z#', $from) === 1 ? $from : self::FORM;

        return new RedirectResponse(PublicUrl::to($path), 303);
    }
}
