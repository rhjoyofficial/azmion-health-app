<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BesideFixtures;

/*
 * plan-WP-24 decision 23: an open session makes nobody the patient. This walks through every Action of every module that is asked by a login about
 * a person, finds them by their shape, and asks each as the health worker, in their own name, with the session open. Each refuses, and none writes.
 * An Action that comes later is walked through as well.
 */

/** Asked by a doctor or by the office about a patient, never by the side of the patient: they ask for a right of their own (their own tests). */
const NOT_OF_THE_PATIENT = ['AcceptDeletion::again', 'AddAllergyFromDoctor::handle', 'MakeDataRequest::forRemoved', 'ListSharedWithDoctor::papers', 'ListSharedWithDoctor::paper',
    'StoreConsultPaper::handle'];

/** @return list<ReflectionMethod> public, and beginning with a login and the id of a person */
function actionsAboutAPerson(): array
{
    $found = [];
    foreach (Finder::create()->files()->in(app_path('Modules'))->path('/^[^\/]+\/Actions\//')->name('*.php') as $file) {
        $class = 'App\\Modules\\'.str_replace(['/', '.php'], ['\\', ''], str_replace('\\', '/', $file->getRelativePathname()));
        if (! class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            [$who, $whom] = [...$method->getParameters(), null, null];
            $isAsked = $who?->getType() instanceof ReflectionNamedType && $who->getType()->getName() === User::class && $whom?->getName() === 'personId';
            if ($isAsked && ! $method->isStatic() && ! in_array($method->getDeclaringClass()->getShortName().'::'.$method->getName(), NOT_OF_THE_PATIENT, true)) {
                $found[] = $method;
            }
        }
    }

    return $found;
}

/** Something of the right type: the question of the right comes before what is asked for. */
function anythingFor(ReflectionParameter $parameter): mixed
{
    $type = $parameter->getType();
    if ($type === null || $type->allowsNull()) {
        return null;
    }
    $name = $type instanceof ReflectionNamedType ? $type->getName() : 'string';

    return match (true) {
        $name === 'string' => (string) Str::uuid7(),
        $name === 'int' => 1,
        $name === 'bool' => false,
        $name === 'array' => [],
        $name === Closure::class => static fn (): null => null,
        enum_exists($name) => $name::cases()[0],
        default => (new ReflectionClass($name))->newInstanceWithoutConstructor(),
    };
}

it('makes the health worker no patient in any Action there is', function (): void {
    $beside = BesideFixtures::open();
    $written = [];
    DB::listen(static function ($query) use (&$written): void {
        if (preg_match('/^\s*(?:insert|delete)\b/i', $query->sql) === 1 && ! str_contains($query->sql, 'audit_') && ! str_contains($query->sql, 'access_log')) {
            $written[] = $query->sql;
        }
    });
    $actions = actionsAboutAPerson();
    $open = [];

    foreach ($actions as $method) {
        $name = $method->getDeclaringClass()->getShortName().'::'.$method->getName();
        app()->forgetScopedInstances();
        $written = [];
        $given = array_map(anythingFor(...), array_slice($method->getParameters(), 2));
        try {
            $answer = $method->invoke(app($method->getDeclaringClass()->getName()), $beside->worker, $beside->person->id, ...$given);
            // A question that is answered by "no", "nothing" or "nobody".
            $says = in_array($answer, [null, false, []], true) && (string) $method->getReturnType() !== 'void' ? null : 'let them in';
        } catch (NotFoundHttpException|AccessDeniedHttpException|AuthorizationException|AuthenticationException) {
            $says = null;
        } catch (Throwable $other) {
            $says = $other::class.': '.Str::limit($other->getMessage(), 120);
        }
        if ($says !== null || $written !== []) {
            $open[$name] = $says ?? 'wrote: '.$written[0];
        }
    }

    expect($open)->toBe([])->and(count($actions))->toBeGreaterThan(70);
});
