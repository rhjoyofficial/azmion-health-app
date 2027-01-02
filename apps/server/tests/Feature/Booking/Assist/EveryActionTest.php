<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ValueSource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BesideFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\MoveFixtures;

/*
 * plan-WP-24 decision 23: an open session makes nobody the patient. This walks through every Action of every module that is asked by a login about
 * a person, finds them by their shape, and asks each as the health worker, in their own name, with the session open. Each refuses, and none writes.
 * An Action that comes later is walked through as well.
 */

/** Asked by a doctor or by the office about a patient, never by the side of the patient: they ask for a right of their own (their own tests). */
const NOT_OF_THE_PATIENT = ['AcceptDeletion::again', 'AddAllergyFromDoctor::handle', 'MakeDataRequest::forRemoved', 'ListSharedWithDoctor::papers', 'ListSharedWithDoctor::paper',
    'StoreConsultPaper::handle'];

/** The inner half of another Action or of a page, which has asked for the right before it calls them. The outer half is walked through. */
const INNER_HALVES = ['GivePharmacyConsent::give', 'GiveReferralConsent::give', 'GiveReferralConsent::withdraw', 'GiveCallTerms::handle', 'RecordConsentTicks::handle',
    'DeletionOfWithdrawal::cancel', 'GrantAccess::handle', 'ShareMoment::give', 'OpenTalk::held', 'KeepChatDanger::handle', 'KeepConsultPaper::handle'];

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
            if ($isAsked && ! $method->isStatic() && ! in_array($method->getDeclaringClass()->getShortName().'::'.$method->getName(), [...NOT_OF_THE_PATIENT, ...INNER_HALVES], true)) {
                $found[] = $method;
            }
        }
    }

    return $found;
}

/** A part of another Action, which holds the transaction; on its own it refuses to run at all. */
const STANDS_IN_ANOTHERS_TRANSACTION = ['HearConsultConsent::given', 'HearConsultConsent::takenBack', 'HearConsultConsent::heardBack', 'OpenForm::hold'];

/** Something of the right type: the question of the right comes before what is asked for. */
function anythingFor(ReflectionParameter $parameter, BesideFixtures $beside, string $itemId): mixed
{
    $known = match ($parameter->getDeclaringClass()?->getShortName().'.'.$parameter->getName()) {
        'UpdateProfile.fields' => ['display_name' => 'Somebody else'],
        'RecordObservations.source' => collect(ValueSource::cases())->first(fn (ValueSource $one): bool => $one !== ValueSource::Report),
        'RecordObservations.values' => [[]],
        default => $parameter->getName() === 'itemId' ? $itemId : null,
    };
    if ($known !== null) {
        return $known;
    }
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
        $name === ListQuery::class => ListQuery::from(request()),
        $name === TimeOrder::class => BookingFixtures::order($beside->patient, $beside->person->id, $beside->slot),
        enum_exists($name) => $name::cases()[0],
        default => (new ReflectionClass($name))->newInstanceWithoutConstructor(),
    };
}

it('makes the health worker no patient in any Action there is', function (): void {
    $beside = BesideFixtures::open();
    AccessFixtures::signIn($beside->worker);
    MoveFixtures::setting('vault.values_open', true);
    $itemId = (string) VaultItem::factory()->create(['person_id' => $beside->person->id])->id;
    Observation::factory()->create(['person_id' => $beside->person->id]);
    $written = [];
    DB::listen(static function ($query) use (&$written): void {
        if (preg_match('/^\s*(?:insert|delete)\b/i', $query->sql) === 1 && ! str_contains($query->sql, 'audit_') && ! str_contains($query->sql, 'access_log')) {
            $written[] = $query->sql;
        }
    });
    $freshPin = new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return true;
        }
    };
    $actions = actionsAboutAPerson();
    $open = [];

    foreach ($actions as $method) {
        $name = $method->getDeclaringClass()->getShortName().'::'.$method->getName();
        app()->forgetScopedInstances();
        // Their PIN is fresh: what stops them is the right, not the PIN.
        app()->instance(StepUpGate::class, $freshPin);
        $given = array_map(fn (ReflectionParameter $one): mixed => anythingFor($one, $beside, $itemId), array_slice($method->getParameters(), 2));
        // What was made to ask with is not what the Action wrote.
        $written = [];
        try {
            $ask = fn (): mixed => $method->invoke(app($method->getDeclaringClass()->getName()), $beside->worker, $beside->person->id, ...$given);
            $answer = in_array($name, STANDS_IN_ANOTHERS_TRANSACTION, true) ? DB::transaction($ask) : $ask();
            // A question that is answered by "no", "nothing" or "nobody". The person has a paper and a number, so an empty list is a refusal.
            $answer = $answer instanceof Paginated ? $answer->data : $answer;
            $says = in_array($answer, [null, false, []], true) && (string) $method->getReturnType() !== 'void' ? null : 'let them in';
        } catch (NotFoundHttpException|AccessDeniedHttpException|AuthorizationException|AuthenticationException) {
            $says = null;
        } catch (AccountsProblem $problem) {
            $says = $problem->problem === 'field_not_allowed' ? null : $problem->problem;
        } catch (Throwable $other) {
            $says = $other::class.': '.Str::limit($other->getMessage(), 120);
        }
        if ($says !== null || $written !== []) {
            $open[$name] = $says ?? 'wrote: '.$written[0];
        }
    }

    expect($open)->toBe([])->and(count($actions))->toBeGreaterThan(70);
});
