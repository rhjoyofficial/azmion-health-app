<?php

declare(strict_types=1);

use Illuminate\Routing\Route as FoundRoute;
use Illuminate\Support\Facades\Route;

/*
 * Nobody of the office reads what the AI wrote about a consult of their own side (security check of 31 Dec 2026). A new door of the office
 * in the AI module fails here until it asks OwnConsults, or stands on the short list with its reason.
 *
 * The doors of the helper of the patients (WP-21) are a group of their own: they open no consult, but a talk. There EVERY action a door
 * takes asks Talks first, before anything else is read. Helper/HelperDoorsTest walks through the same doors as a stranger.
 */

/** Doors of the office that hold nothing of one consult, and why. */
const AI_OFFICE_WITHOUT_CONSULT = [
    'admin.ai.show' => 'states, switches and cost',
    'admin.ai.test' => 'sends a test of our own',
    'admin.ai.changes' => 'sums by doctor and month',
    'admin.consults.ai.ask' => 'asks for the reason and reads nothing',
];

/** Only what bears the name AND stands at the address of the helper. Anything else counts as a door of the office. */
function aiIsPatientDoor(FoundRoute $route): bool
{
    return (str_starts_with((string) $route->getName(), 'app.helper.') && preg_match('~^app/helper(/|$)~', $route->uri()) === 1)
        || (str_starts_with((string) $route->getName(), 'api.helper.') && preg_match('~^api/v1/helper(/|$)~', $route->uri()) === 1);
}

/** @return array<string, array{class-string, string}> name of the route => its controller and method */
function aiDoors(bool $ofPatients): array
{
    $doors = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        assert($route instanceof FoundRoute);
        $action = (string) $route->getActionName();
        if (str_starts_with($action, 'App\\Modules\\AI\\') && ! str_starts_with($route->uri(), 'console/') && aiIsPatientDoor($route) === $ofPatients) {
            [$class, $method] = explode('@', $action.'@__invoke');
            $doors[(string) $route->getName()] = [$class, $method];
        }
    }

    return $doors;
}

test('every door of the office to the AI asks whose consult it is, or reads none', function (): void {
    $doors = aiDoors(ofPatients: false);
    expect($doors)->toHaveKey('admin.consults.ai.open')->and(array_diff_key(AI_OFFICE_WITHOUT_CONSULT, $doors))->toBe([]);

    foreach (array_diff_key($doors, AI_OFFICE_WITHOUT_CONSULT) as $name => [$class, $method]) {
        $asks = false;
        foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();
            $file = $type instanceof ReflectionNamedType && str_starts_with($type->getName(), 'App\\Modules\\AI\\Actions\\') ? (new ReflectionClass($type->getName()))->getFileName() : false;
            $asks = $asks || ($file !== false && str_contains((string) file_get_contents($file), '->isOwn('));
        }
        expect($asks)->toBeTrue("{$name}: its action does not ask OwnConsults::isOwn");
    }
});

test('a door that says it reads no consult takes none', function (): void {
    foreach (['admin.ai.show', 'admin.ai.test', 'admin.ai.changes'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->uri())->not->toContain('{consult}');
    }
});

/** @return list<class-string> the actions of this module that a method takes, also through a helper class of the controllers */
function aiActionsOf(ReflectionMethod $method): array
{
    $actions = [];
    foreach ($method->getParameters() as $parameter) {
        $type = $parameter->getType();
        $name = $type instanceof ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : '';
        if (str_starts_with($name, 'App\\Modules\\AI\\Actions\\')) {
            $actions[] = $name;
        } elseif (str_starts_with($name, 'App\\Modules\\AI\\')) {
            $inside = (new ReflectionClass($name))->getConstructor();
            array_push($actions, ...($inside === null ? [] : aiActionsOf($inside)));
        }
    }

    return array_values(array_unique($actions));
}

test('every action behind a door of the helper asks first whose talk or whose person it is', function (): void {
    $doors = aiDoors(ofPatients: true);
    expect($doors)->toHaveKeys(['app.helper.page', 'app.helper.talks.send', 'api.helper.start', 'api.helper.talks.send']);

    foreach ($doors as $name => [$class, $method]) {
        $actions = aiActionsOf(new ReflectionMethod($class, $method));
        expect($actions)->not->toBe([], "{$name} takes no action, so nobody asks");
        foreach ($actions as $action) {
            // The first statement of handle(). Only the question about a permission may stand before it.
            expect((string) file_get_contents((string) (new ReflectionClass($action))->getFileName()))->toMatch(
                '/public function handle\([^{]*\{\s*(?:Gate::forUser\(\$user\)->authorize\([^;]+;\s*)?(?:\$talk = )?\$this->talks->(?:mine\(\$user, \$talkId\)|mayUse\(\$user, \$personId\));/',
                "{$name}: {$action} does not ask Talks first",
            );
        }
    }
});
