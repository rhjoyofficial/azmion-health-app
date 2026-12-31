<?php

declare(strict_types=1);

use Illuminate\Routing\Route as FoundRoute;
use Illuminate\Support\Facades\Route;

/*
 * Nobody of the office reads what the AI wrote about a consult of their own side (security check of 31 Dec 2026). A new door of the office
 * in the AI module fails here until it asks OwnConsults, or stands on the short list with its reason.
 */

/** Doors of the office that hold nothing of one consult, and why. */
const AI_OFFICE_WITHOUT_CONSULT = [
    'admin.ai.show' => 'states, switches and cost',
    'admin.ai.test' => 'sends a test of our own',
    'admin.ai.changes' => 'sums by doctor and month',
    'admin.consults.ai.ask' => 'asks for the reason and reads nothing',
];

/** @return array<string, array{class-string, string}> name of the route => its controller and method */
function aiOfficeDoors(): array
{
    $doors = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        assert($route instanceof FoundRoute);
        $action = (string) $route->getActionName();
        if (str_starts_with($action, 'App\\Modules\\AI\\') && ! str_starts_with($route->uri(), 'console/')) {
            [$class, $method] = explode('@', $action.'@__invoke');
            $doors[(string) $route->getName()] = [$class, $method];
        }
    }

    return $doors;
}

test('every door of the office to the AI asks whose consult it is, or reads none', function (): void {
    $doors = aiOfficeDoors();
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
