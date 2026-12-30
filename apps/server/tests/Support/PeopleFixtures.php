<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\ETag;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Fixtures of the WP-08 group A tests (profiles, families, invitations, caregivers). A class, not Pest helper functions,
 * so every test file can use them without two files declaring the same global function (CLAUDE.md trap).
 */
final class PeopleFixtures
{
    /** The shared props (HandleInertiaRequests), left out of page() unless the page's own contract names the key. */
    private const array SHARED = ['errors', 'notices', 'brand', 'prefs', 'auth', 'sampleMode', 'sessionTimeout', 'sidebar', 'stepUp', 'problem', 'pickedPerson', 'menuCounts', 'unreadNotices'];

    /**
     * A signed-up patient with an own profile and the current sign-up consent.
     *
     * @return array{0: User, 1: Person}
     */
    public static function patient(string $name = 'Rahima Begum', string $birthDate = '1990-04-12'): array
    {
        $user = FlowsFixtures::patient();
        $person = Person::query()->where('user_id', $user->id)->firstOrFail();
        DB::table('persons')->where('id', $person->id)->update(['display_name' => $name, 'birth_date' => $birthDate]);

        return [$user, $person->refresh()];
    }

    /** A family group held by $holder (its live holder row), with the holder's roles synced. */
    public static function group(Person $holder, int $max = 12): FamilyGroup
    {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => $max]);
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
        self::sync($holder);

        return $group->refresh();
    }

    /** $person as an adult of $group, roles synced. */
    public static function adult(FamilyGroup $group, Person $person, bool $manages = true): FamilyMember
    {
        $member = FamilyMember::factory()->adult()->create([
            'family_group_id' => $group->id, 'person_id' => $person->id, 'can_manage_dependants' => $manages,
        ]);
        self::syncGroup($group);

        return $member;
    }

    /** A dependant of $group without a login; the roles of the group's adults synced. */
    public static function dependant(FamilyGroup $group, string $name = 'Tuni', string $birthDate = '2020-05-01', string $relationship = 'daughter'): Person
    {
        $creator = User::query()->findOrFail($group->refresh()->holder_user_id);
        $person = Person::factory()->dependant()->create(['display_name' => $name, 'birth_date' => $birthDate, 'created_by' => $creator->id]);
        FamilyMember::factory()->dependant()->create([
            'family_group_id' => $group->id, 'person_id' => $person->id, 'relationship' => $relationship,
        ]);
        self::syncGroup($group);

        return $person->refresh();
    }

    /** Live family-share grants of $person's record to $to, one per scope. @param list<string> $scopes */
    public static function share(Person $person, User $to, array $scopes): void
    {
        foreach ($scopes as $scope) {
            AccessGrant::factory()->create([
                'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $to->id, 'scope' => $scope,
                'valid_from' => CarbonImmutable::now()->subHour(), 'granted_by' => $person->user_id ?? $to->id,
            ]);
        }
    }

    /** Signs $user in on the patient website (a live device session); with a step-up confirmed now when $stepUp. */
    public static function web(User $user, bool $stepUp = false): void
    {
        app('auth')->forgetGuards();
        $session = FlowsFixtures::webSession($user, Surface::PatientWeb);
        if ($stepUp) {
            DeviceSession::query()->where('user_id', $user->id)->update(['step_up_at' => CarbonImmutable::now()]);
        }
        test()->actingAs($user)->withSession($session);
    }

    /** An Inertia form post of the patient website, sent from $from (the page the form is on). */
    public static function form(string $method, string $url, array $data = [], string $from = '/app/account'): TestResponse
    {
        app()->forgetScopedInstances();

        return test()->{$method}($url, self::shown($data), ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url($from)]);
    }

    /** A full visit of a page of the patient website, as a new request (nothing memoised from the one before). */
    public static function visit(string $url): TestResponse
    {
        app()->forgetScopedInstances();

        return test()->get($url);
    }

    /** The Inertia component and its own props (as JSON) of a page that opens. @return array{0: string, 1: array<string, mixed>} */
    public static function page(string $url): array
    {
        $page = json_decode((string) json_encode(self::visit($url)->assertOk()->viewData('page')), true);
        $component = (string) $page['component'];
        $shared = array_filter(self::SHARED, fn (string $key): bool => ! AccountsPagesContract::declares($component, $key) && ! PaymentPagesContract::declares($component, $key));

        return [$component, array_diff_key($page['props'], array_flip($shared))];
    }

    /** The words a refused form shows on its page, by field (the shared `errors`). @return array<string, string> */
    public static function errors(TestResponse $answer): array
    {
        if ($answer->isServerError()) {
            return [];
        }
        // The session store keeps the bag as an array once the request has saved it.
        $bags = json_decode((string) json_encode(session('errors') ?? []), true);
        $messages = $bags['default']['messages'] ?? $bags['default'] ?? [];

        return array_map(fn (array $lines): string => (string) $lines[0], $messages);
    }

    /** A JSON call of the app with these headers, as a new request. @param array<string, mixed> $data @param array<string, string> $headers */
    public static function api(string $method, string $url, array $data = [], array $headers = []): TestResponse
    {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return test()->json($method, $url, self::shown($data), $headers);
    }

    /**
     * What a page or the app does with every consent it sends: beside `versions` stands the language of the text it showed.
     * A test about that language writes the field itself (null: it is missing).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function shown(array $data): array
    {
        return is_array($data['versions'] ?? null) && $data['versions'] !== [] ? $data + ['shownLocale' => 'bn'] : $data;
    }

    /** The headers of an app call of $user (a finished app sign-in), English answers. @return array<string, string> */
    public static function app(User $user, bool $stepUp = false): array
    {
        [$token, $device] = FlowsFixtures::appToken($user);
        if ($stepUp) {
            DeviceSession::query()->whereKey($device)->update(['step_up_at' => CarbonImmutable::now()]);
        }

        return ['Authorization' => 'Bearer '.$token, 'Accept-Language' => 'en'];
    }

    /** The one notice of $key: its row, the body read through the model (it is stored encrypted). */
    public static function notice(string $key): Notification
    {
        return Notification::query()->where('template_key', $key)->sole();
    }

    /** The row version of a person, as a page or a GET shows it. */
    public static function version(Person $person): string
    {
        return (string) ETag::of('persons', $person->id);
    }

    public static function sync(Person $person): void
    {
        if ($person->user_id !== null) {
            app(SyncPatientSideRoles::class)->handle(User::query()->findOrFail($person->user_id));
        }
    }

    private static function syncGroup(FamilyGroup $group): void
    {
        $ids = DB::table('family_members')->where('family_group_id', $group->id)->whereNull('left_at')->pluck('person_id');
        Person::query()->whereIn('id', $ids)->whereNotNull('user_id')->get()->each(fn (Person $person) => self::sync($person));
    }
}
