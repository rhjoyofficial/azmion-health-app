<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\Middleware\CanAny;
use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Middleware\SignedPlayAddress;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Http\Middleware\EnsureHealthAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Modules\Accounts\Http\Middleware\BackToList;
use App\Modules\Accounts\Http\Middleware\BindDataSubject;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Middleware\EnsureConsentCurrent;
use App\Modules\Accounts\Http\Middleware\RequireIfMatch;
use App\Modules\Admin\Http\Middleware\SettingStepUp;
use App\Modules\Booking\Http\Middleware\InOpenSession;
use App\Modules\Booking\Http\Middleware\LimitOfficeSearch;
use App\Modules\Booking\Http\Middleware\TokenOrGuest;
use App\Modules\Calls\Http\Middleware\CallPageHeaders;
use App\Modules\Doctors\Http\Middleware\ClosedApplication;
use App\Modules\Doctors\Http\Middleware\OneUploadAtATime;
use App\Modules\Doctors\Http\Middleware\RegistrationOpen;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Http\Middleware\EnsureDeviceSessionActive;
use App\Modules\Foundation\Http\Middleware\EnsureSurface;
use App\Modules\Foundation\Http\Middleware\EnsureTokenFresh;
use App\Modules\Foundation\Http\Middleware\GuestSurface;
use App\Modules\Foundation\Http\Middleware\IdleTimeout;
use App\Modules\Foundation\Http\Middleware\Landing;
use App\Modules\Foundation\Http\Middleware\NoStore;
use App\Modules\Foundation\Http\Middleware\RequireFreshStepUp;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Prescriptions\Http\Middleware\CheckPageAnswer;
use App\Modules\Vault\Http\Middleware\BackToRecords;
use App\Modules\Web\Http\Middleware\KeptForAnHour;
use App\Modules\Web\Http\Middleware\SaysOnlyEnough;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Horizon\Http\Middleware\Authenticate as HorizonAuthenticate;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Laravel\Sentinel\Http\Middleware\SentinelMiddleware;
use LogicException;

/**
 * Who may call each route (plan-WP-26 part 6): every route of the app against the 15 roles of spec/03 and somebody who is not signed in.
 * Nothing is read from a name. A second address is registered with the doors of the route, as the router sorts them, and an answer of its
 * own behind them; each role knocks there with a real session or a real token. Doors that do not ask who somebody is are left out and named
 * beside the role: whose person it is, the fresh PIN, the signed address, the limit. Whether a record belongs to the caller is asked by the
 * tests of strangers, not here.
 */
final class RouteTable
{
    public const array ROLES = ['PAT', 'FAD', 'DEP', 'CG', 'DOC', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];

    /** Somebody who is not signed in. */
    public const string NOBODY = 'GUEST';

    private const string THROUGH = 'through every door';

    /** These ask who somebody is: each role really walks through them. */
    private const array DOORS = [
        Authenticate::class, EnsureDeviceSessionActive::class, EnsureSurface::class, IdleTimeout::class, EnsureTokenFresh::class,
        CheckForAnyAbility::class, CheckAbilities::class, Authorize::class, CanAny::class, GuestSurface::class, TokenOrGuest::class,
        EnsureConsentCurrent::class, HorizonAuthenticate::class, SentinelMiddleware::class,
    ];

    /** These ask something else, with the word that stands in the table (null: nothing that guards anything). */
    private const array OTHERS = [
        BindPerson::class => 'person', BindDataSubject::class => 'subject', InOpenSession::class => 'open session',
        RequireFreshStepUp::class => 'PIN', SettingStepUp::class => 'PIN for some', ValidateSignature::class => 'signed', SignedPlayAddress::class => 'signed',
        Idempotency::class => 'once', RequireIfMatch::class => 'version', RegistrationOpen::class => 'sign-up open', ThrottleRequests::class => 'limit',
        LimitOfficeSearch::class => 'limit of searches', EnsureHealthAccess::class => 'health token', OneUploadAtATime::class => 'one upload',
        NoStore::class => null, BackToList::class => null, SiteRobotsHeader::class => null, ClosedApplication::class => null, CallPageHeaders::class => null,
        Landing::class => null, BackToRecords::class => null, CheckPageAnswer::class => null, SetCacheHeaders::class => null, SaysOnlyEnough::class => null,
        KeptForAnHour::class => null,
    ];

    /** @var array<string, User> */
    private array $callers = [];

    /** @var array<string, array<string, string>> the headers of the app */
    private array $tokens = [];

    /** @param  array<string, Closure(User, RoutingRoute): mixed>  $records  a record of this caller (or one that is nobody's) for a door that asks about one, by the name in the address */
    public function __construct(private readonly array $records)
    {
        foreach (self::ROLES as $code) {
            // A dependant has no login, and the database gives this role to none (user_roles_kind_guard): a login without any role stands for it.
            $user = FlowsFixtures::login($code === 'DEP' ? [] : [$code]);
            $this->callers[$code] = $user;
            if ($user->account_kind === 'doctor') {
                Doctor::factory()->create(['user_id' => $user->id]);
            }
        }
    }

    /**
     * One line for each method and address, sorted: "GET admin/roles | ADM | foundation.roles.manage | limit:api".
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                [$doors, $keys, $others] = $this->sorted($route);
                $routes[] = [$method, $route->uri(), $doors, $keys, $others];
            }
        }
        $through = $this->walk($routes);
        $lines = array_map(static fn (array $of): string => rtrim(implode(' | ', [
            "{$of[0]} {$of[1]}", self::words($through[self::name($of[0], $of[1], $of[2])]), implode(' + ', $of[3]) ?: '-', implode(', ', $of[4]) ?: '-',
        ])), $routes);
        sort($lines);

        return $lines;
    }

    /** @return array{0: list<string>, 1: list<string>, 2: list<string>} the doors, their keys, the words of what else is asked */
    private function sorted(RoutingRoute $route): array
    {
        [$doors, $keys, $others] = [[], [], []];
        $groups = array_merge(...array_values(app(Router::class)->getMiddlewareGroups()));
        foreach (app(Router::class)->gatherRouteMiddleware($route) as $door) {
            if (! is_string($door)) {
                throw new LogicException("{$route->uri()} has a door without a name");
            }
            [$class, $asks] = [...explode(':', $door, 2), ''];
            if (in_array($class, self::DOORS, true)) {
                $doors[] = $door;
                if (in_array($class, [Authorize::class, CanAny::class], true)) {
                    $keys[] = $class === CanAny::class ? str_replace(',', ' or ', $asks) : $asks;
                }
            } elseif (array_key_exists($class, self::OTHERS)) {
                $word = self::OTHERS[$class];
                $others[] = $word === null ? '' : rtrim("{$word}:{$asks}", ':');
            } elseif ($class !== HandleInertiaRequests::class) {
                // The rest belongs to a group (cookies, session, language); a new door has to be put into one of the two lists.
                in_array($class, $groups, true)
                    || throw new LogicException("RouteTable does not know {$class} ({$route->uri()}): does it ask who somebody is?");
                $doors[] = $door;
            }
        }

        return [$doors, $keys, array_values(array_filter(array_unique($others)))];
    }

    /** @param list<string> $doors */
    private static function name(string $method, string $uri, array $doors): string
    {
        preg_match_all('/\{(doctor|exception|setting|offer|file)\}/', $uri, $asked);
        $ofRecord = array_filter($asked[1], static fn (string $name): bool => array_filter($doors, static fn (string $door): bool => str_starts_with($door, Authorize::class) && in_array($name, explode(',', $door), true)) !== []);

        return implode("\n", [$method === 'GET' ? 'GET' : 'POST', str_starts_with($uri, 'api/') ? 'api' : 'web', implode('/', $ofRecord), ...$doors]);
    }

    /**
     * Every different row of doors once, by every role.
     *
     * @param  list<array{0: string, 1: string, 2: list<string>, 3: list<string>, 4: list<string>}>  $routes
     * @return array<string, list<string>>
     */
    private function walk(array $routes): array
    {
        $at = [];
        foreach ($routes as [$method, $uri, $doors]) {
            $name = self::name($method, $uri, $doors);
            if (isset($at[$name])) {
                continue;
            }
            [$verb, $side, $asked] = explode("\n", $name);
            $at[$name] = [$verb, ($side === 'api' ? 'api/' : '').'table-of-routes/'.count($at), $asked];
            $record = $asked === '' ? '' : '/{'.str_replace('/', '}/{', $asked).'}';
            // The closure takes nothing, so only the binders below make a record of what stands in the address.
            Route::match([$verb], $at[$name][1].$record, static fn () => response(self::THROUGH))->middleware($doors);
        }
        $through = array_fill_keys(array_keys($at), []);
        foreach ([self::NOBODY, ...self::ROLES] as $role) {
            foreach ($this->records as $name => $record) {
                Route::bind($name, fn (string $value, RoutingRoute $route): mixed => $record($this->callers[$role] ?? $this->callers['ADM'], $route));
            }
            $session = $this->signIn($role);
            foreach ($at as $name => [$verb, $address, $asked]) {
                $answer = $this->knock($role, $session, $verb, '/'.$address.($asked === '' ? '' : str_repeat('/1', substr_count($asked, '/') + 1)));
                if ($answer->baseResponse->getContent() === self::THROUGH) {
                    $through[$name][] = $role;
                } elseif (! in_array($answer->baseResponse->getStatusCode(), [302, 303, 401, 403, 404, 423], true)) {
                    throw new LogicException("{$role} got {$answer->baseResponse->getStatusCode()} (".mb_substr((string) $answer->exception?->getMessage(), 0, 300).") at {$name}");
                }
            }
        }

        return $through;
    }

    /** @return array<string, mixed> the session of this role on the website */
    private function signIn(string $role): array
    {
        $user = $this->callers[$role] ?? null;
        if ($user === null) {
            return [];
        }
        if ($user->account_kind === 'patient' || $user->account_kind === 'doctor') {
            [$token] = FlowsFixtures::appToken($user, $user->account_kind === 'patient' ? Surface::PatientApp : Surface::DoctorApp);
            $this->tokens[$role] = ['Authorization' => 'Bearer '.$token];
        }

        return FlowsFixtures::webSession($user, Surface::webFor($user->account_kind));
    }

    /** @param array<string, mixed> $session */
    private function knock(string $role, array $session, string $verb, string $address): TestResponse
    {
        $test = test();
        $test->flushSession();
        $test->flushHeaders();
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        if (str_starts_with($address, '/api/') && isset($this->tokens[$role])) {
            return $test->json($verb, $address, [], $this->tokens[$role]);
        }
        if (isset($this->callers[$role])) {
            $test->actingAs($this->callers[$role])->withSession($session);
        }

        return $test->call($verb, $address);
    }

    /** @param list<string> $roles */
    private static function words(array $roles): string
    {
        return match (true) {
            count($roles) === count(self::ROLES) + 1 => 'everybody',
            $roles === self::ROLES => 'every login',
            $roles === [self::NOBODY] => 'only without a login',
            $roles === [] => 'no role',
            default => implode(' ', $roles),
        };
    }
}
