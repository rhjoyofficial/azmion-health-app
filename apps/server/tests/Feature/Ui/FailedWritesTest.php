<?php

declare(strict_types=1);

use App\Http\Errors\ErrorPages;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as AppRoute;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * Every write route of the web surfaces, from the list of routes: when it fails, a write of Inertia gets the plain status and never a
 * page. A page is a success for Inertia: "The video is approved" was said about a video that was not approved, and with debug on
 * nobody saw it. A route that is added tomorrow is walked tomorrow.
 *
 * The failure is made in two places: before anything of the route ran, and in the place of the controller, inside the web group.
 */

const FAILED_WRITE_SECRET = 'boom-in-the-server';

beforeEach(function (): void {
    $this->withoutVite();
    config(['app.debug' => false]);
});

/** @return array<string, AppRoute> every route of the web group that takes a write, by "METHOD address" */
function fwRoutes(): array
{
    $writes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $methods = array_values(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
        if ($methods !== [] && in_array('web', $route->gatherMiddleware(), true)) {
            $writes[$methods[0].' '.$route->uri()] = $route;
        }
    }

    return $writes;
}

/** Something the address takes in this place: nothing is looked up before the failure, so any id will do. */
function fwValue(AppRoute $route, string $parameter): string
{
    $pattern = $route->wheres[$parameter] ?? '[^/]+';
    foreach (['0198c0de-0000-7000-8000-000000000001', 'group.setting', 'some_word', '1', 'loyalty', 'soap', '2027-01-15', 'csv'] as $value) {
        if (preg_match('#^(?:'.$pattern.')$#', $value) === 1) {
            return $value;
        }
    }

    throw new LogicException("Add a value for {{$parameter}} of {$route->uri()}: it must match {$pattern}.");
}

function fwSend(string $name, AppRoute $route): TestResponse
{
    [$method, $uri] = explode(' ', $name, 2);
    $path = '/'.preg_replace_callback('/\{(\w+)[^}]*\}/', fn (array $found): string => fwValue($route, $found[1]), $uri);

    return test()->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->from('/')->call($method, $path, server: test()->transformHeadersToServerVars([]));
}

/** What is wrong with the answer to a failed write, or null. */
function fwWrong(TestResponse $answer, int $status): ?string
{
    return match (true) {
        $answer->getStatusCode() !== $status => "answers {$answer->getStatusCode()}",
        $answer->headers->has('X-Inertia') => 'answers with a page',
        str_contains((string) $answer->getContent(), 'data-page') => 'answers with the root view',
        str_contains((string) $answer->getContent(), FAILED_WRITE_SECRET) => 'tells the error itself',
        default => null,
    };
}

it('finds the write routes of every surface', function (): void {
    $uris = array_map(fn (string $name): string => explode(' ', $name, 2)[1], array_keys(fwRoutes()));
    $of = fn (string $area): int => count(array_filter($uris, fn (string $uri): bool => str_starts_with($uri, "{$area}/")));

    // Lower than today's numbers: they show that the walk is not empty, and may grow without a change here.
    expect($of('admin'))->toBeGreaterThan(80)->and($of('console'))->toBeGreaterThan(20)->and($of('app'))->toBeGreaterThan(50);
});

it('leaves out only what Inertia never calls: the API of the phone app, the pages of Horizon, the file store, the doors of the bank and of the call server, the check of a paper, the place where a browser tells what it stopped, and the form of the contact page, which asks by itself', function (): void {
    $writes = array_filter(Route::getRoutes()->getRoutes(), fn (AppRoute $route): bool => array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== []);
    $walked = array_map(spl_object_id(...), fwRoutes());
    $left = array_filter($writes, fn (AppRoute $route): bool => ! in_array(spl_object_id($route), $walked, true));

    expect(count($left) + count($walked))->toBe(count($writes))
        ->and(array_values(array_filter(
            array_map(fn (AppRoute $route): string => $route->uri(), $left),
            fn (string $uri): bool => preg_match('#^(api/v1/|horizon/api/|storage/\{path\}$|webhooks/sslcommerz/ipn$|webhooks/livekit$|policy-reports$|\{locale\}/contact$|payments/sslcommerz/return/\{result\}$|\{locale\}/rx/\{code\}/\{version\}$)#', $uri) !== 1,
        )))->toBe([]);
});

it('answers a write that fails before the route ran with the plain status', function (): void {
    Event::listen(RouteMatched::class, fn () => throw new RuntimeException(FAILED_WRITE_SECRET));
    $wrong = [];
    foreach (fwRoutes() as $name => $route) {
        $wrong[$name] = fwWrong(fwSend($name, $route), 500);
    }

    expect(array_filter($wrong))->toBe([]);
});

it('answers a write whose controller fails with the plain status', function (int $status): void {
    $fail = fn () => $status === 500 ? throw new RuntimeException(FAILED_WRITE_SECRET) : abort($status);
    $wrong = [];
    foreach (fwRoutes() as $name => $route) {
        // Who may do it and what it is about are asked by the middleware of the route: here only the failure behind them counts.
        $route->setAction(['uses' => $fail, 'middleware' => ['web'], 'excluded_middleware' => [SubstituteBindings::class], 'prefix' => $route->getPrefix(), 'as' => $route->getName()]);
        $route->flushController();
        $route->computedMiddleware = null;
        $wrong[$name] = fwWrong(fwSend($name, $route), $status);
    }

    expect(array_filter($wrong))->toBe([]);
})->with([403, 404, 500, 503]);

it('sends a write on a page that was open too long back with an error, so that nothing takes it for a save', function (): void {
    Event::listen(RouteMatched::class, fn () => throw new TokenMismatchException);
    // Nobody is signed in here, and with these two such a person loses nothing (LostStep).
    $losesNothing = ['POST sign-out', 'POST session/keepalive'];
    expect(fwRoutes())->toHaveKeys($losesNothing);
    $wrong = [];
    foreach (fwRoutes() as $name => $route) {
        $answer = fwSend($name, $route);
        $wrong[$name] = match (true) {
            $answer->getStatusCode() !== 303 => "answers {$answer->getStatusCode()}",
            session('errors')?->keys() !== (in_array($name, $losesNothing, true) ? null : ['expired']) => 'has the wrong error',
            default => null,
        };
        $this->flushSession();
    }

    expect(array_filter($wrong))->toBe([]);
});

it('is played in the browser tests as it is here', function (): void {
    expect((string) file_get_contents(resource_path('js/kit/test/played-server.ts')))
        ->toContain('const STATUSES_WITH_A_PAGE = ['.implode(', ', ErrorPages::STATUSES).'];');
});
