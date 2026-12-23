<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Actions\Access\UnhideItem;
use App\Modules\Accounts\Events\ItemHidden;
use App\Modules\Accounts\Events\ItemShown;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Vault\Models\Observation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 18 (RL-02, RL-14, FR-ACC-10): a person, or who manages them, hides one item from everyone or from
 * one adult; the sharing page shows it again; PrivacyFilter is what every later module asks. The filter is tried on
 * observations, the simplest table of the four item types that exists.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

/**
 * Karim with his wife Salma, who may see his measurements by a share, and Nasrin, his caregiver.
 *
 * @return array{karim: User, karimP: Person, salma: User, nasrin: User, tuni: Person}
 */
function hidFamily(): array
{
    [$karim, $karimP] = PeopleFixtures::patient('Karim Ali');
    [$salma, $salmaP] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($karimP);
    PeopleFixtures::adult($group, $salmaP, manages: false);
    $tuni = PeopleFixtures::dependant($group, 'Tuni');
    PeopleFixtures::share($karimP, $salma, ['profile', 'vault_all']);
    $nasrin = ActingFor::asCaregiver($karimP, ['vault_all']);

    return compact('karim', 'karimP', 'salma', 'nasrin', 'tuni');
}

function hidUuid(): string
{
    return strtolower((string) Str::uuid7());
}

/** The answer of the step-up gate for an Action that is called without a request. */
function hidStepUp(bool $fresh): void
{
    app()->instance(StepUpGate::class, new class($fresh) implements StepUpGate
    {
        public function __construct(private readonly bool $fresh) {}

        public function isFresh(): bool
        {
            return $this->fresh;
        }
    });
}

/** A rule row as the page made it. */
function hidRule(Person $person, string $type = 'observation', ?string $itemId = null, ?User $from = null): PrivacyRule
{
    return PrivacyRule::factory()->create(['person_id' => $person->id, 'item_type' => $type, 'item_id' => $itemId ?? hidUuid(), 'hidden_from_user_id' => $from?->id]);
}

it('hides an item from everyone or from one adult, from the page and from the app', function (string $side, bool $one): void {
    $f = hidFamily();
    $form = ['item_type' => 'prescription', 'item_id' => hidUuid()] + ($one ? ['hidden_from_user_id' => $f['salma']->id] : []);

    if ($side === 'web') {
        PeopleFixtures::web($f['karim']);
        PeopleFixtures::form('post', "/app/people/{$f['karimP']->id}/hidden-items", $form, '/app/account')
            ->assertStatus(303)->assertRedirect('/app/account')->assertSessionHasNoErrors();
    } else {
        $answer = PeopleFixtures::api('POST', "/api/v1/profiles/{$f['karimP']->id}/hidden-items", $form, PeopleFixtures::app($f['karim']))->assertCreated();
        expect($answer->json())->toHaveKeys(['id', 'item_type', 'item_id', 'hidden_from', 'hidden_at'])
            ->and($answer->json('hidden_from'))->toBe($one ? ['id' => $f['salma']->id, 'name' => 'Salma Ali'] : null);
    }

    $rule = PrivacyRule::query()->sole();
    expect($rule->only(['person_id', 'item_type', 'item_id', 'hidden_from_user_id']))
        ->toBe(['person_id' => $f['karimP']->id, 'item_type' => 'prescription', 'item_id' => $form['item_id'], 'hidden_from_user_id' => $one ? $f['salma']->id : null]);
    $audit = AccessFixtures::audits('privacy_rule.hidden');
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($rule->id)
        ->and($audit[0]->actor_user_id)->toBe($f['karim']->id)
        ->and($audit[0]->acting_for_person_id)->toBeNull();
})->with(['web', 'app'])->with(['from everyone' => false, 'from one adult' => true]);

it('lets a family manager hide an item of a dependant and writes who was acted for', function (): void {
    $f = hidFamily();

    PeopleFixtures::api('POST', "/api/v1/profiles/{$f['tuni']->id}/hidden-items", ['item_type' => 'consult', 'item_id' => hidUuid()], PeopleFixtures::app($f['karim']))->assertCreated();

    ActingFor::assertAuditedActingFor($f['tuni']->id, 'privacy_rule.hidden');
});

it('keeps one rule when the same item is hidden twice, and writes nothing the second time', function (): void {
    $f = hidFamily();
    $form = ['item_type' => 'vault_item', 'item_id' => hidUuid()];
    $url = "/api/v1/profiles/{$f['karimP']->id}/hidden-items";
    $first = PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($f['karim']))->assertCreated();
    Event::fake([ItemHidden::class]);

    $again = PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($f['karim']))->assertOk();

    expect($again->json())->toBe($first->json())
        ->and(PrivacyRule::query()->count())->toBe(1)
        ->and(AccessFixtures::audits('privacy_rule.hidden'))->toHaveCount(1);
    Event::assertNotDispatched(ItemHidden::class);
});

it('shows an item again at once after a fresh step-up, from the page and from the app, for the person and for a dependant', function (string $whose, string $side): void {
    $f = hidFamily();
    $person = $f[$whose];
    $rule = hidRule($person, from: $f['salma']);
    $kept = hidRule($person);
    $page = "/app/people/{$person->id}/sharing";

    if ($side === 'web') {
        PeopleFixtures::web($f['karim'], stepUp: true);
        PeopleFixtures::form('delete', "/app/people/{$person->id}/hidden-items/{$rule->id}", [], $page)->assertStatus(303)->assertRedirect($page)
            ->assertSessionHasNoErrors()->assertSessionMissing(AuthProblem::FLASH);
    } else {
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$person->id}/hidden-items/{$rule->id}", headers: PeopleFixtures::app($f['karim'], stepUp: true))->assertNoContent();
    }

    expect(PrivacyRule::query()->pluck('id')->all())->toBe([$kept->id]);
    $audit = AccessFixtures::audits('privacy_rule.removed');
    expect($audit)->toHaveCount(1)->and($audit[0]->subject_id)->toBe($rule->id);
})->with(['the person' => 'karimP', 'a dependant' => 'tuni'])->with(['web', 'app']);

it('shows nothing again without a fresh step-up or in the cool-off, while hiding asks for neither', function (string $whose, string $side): void {
    $f = hidFamily();
    $person = $f[$whose];
    $rule = hidRule($person, from: $f['salma']);
    $page = "/app/people/{$person->id}/hidden-items";
    $api = "/api/v1/profiles/{$person->id}/hidden-items";
    $show = function (string $code, int $status, bool $stepUp) use ($f, $side, $rule, $page, $api): void {
        if ($side === 'web') {
            PeopleFixtures::web($f['karim'], $stepUp);
            PeopleFixtures::form('delete', "{$page}/{$rule->id}")->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', $code);
        } else {
            PeopleFixtures::api('DELETE', "{$api}/{$rule->id}", headers: PeopleFixtures::app($f['karim'], $stepUp))->assertStatus($status)->assertJsonPath('code', $code);
        }
    };

    $show('step_up_required', 403, false);
    $f['karim']->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    $show('cooloff_active', 409, true);
    expect(PrivacyRule::query()->pluck('id')->all())->toBe([$rule->id])->and(AccessFixtures::audits('privacy_rule.removed'))->toBe([]);

    $form = ['item_type' => 'consult', 'item_id' => hidUuid()];
    if ($side === 'web') {
        PeopleFixtures::web($f['karim']);
        PeopleFixtures::form('post', $page, $form)->assertStatus(303)->assertSessionHasNoErrors()->assertSessionMissing(AuthProblem::FLASH);
    } else {
        PeopleFixtures::api('POST', $api, $form, PeopleFixtures::app($f['karim']))->assertCreated();
    }
    expect(PrivacyRule::query()->count())->toBe(2);
})->with(['the person' => 'karimP', 'a dependant' => 'tuni'])->with(['web', 'app']);

it('asks for the step-up in the Action itself, not on the route alone', function (): void {
    $f = hidFamily();
    $rule = hidRule($f['karimP']);
    hidStepUp(false);

    expect(fn () => app(UnhideItem::class)->handle($f['karim'], $f['karimP']->id, $rule->id))->toThrow(AuthProblem::class, 'step_up_required')
        ->and(PrivacyRule::query()->count())->toBe(1);
});

it('lists the hidden items on the sharing page and in the app, the newest first', function (): void {
    $f = hidFamily();
    $old = hidRule($f['karimP'], 'consult');
    DB::table('privacy_rules')->where('id', $old->id)->update(['created_at' => CarbonImmutable::now()->subDay()]);
    $new = hidRule($f['karimP'], 'prescription', from: $f['salma']);
    hidRule($f['tuni']);
    PeopleFixtures::web($f['karim']);

    [$component, $props] = PeopleFixtures::page("/app/people/{$f['karimP']->id}/sharing");

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_column($props['hidden'], 'ruleId'))->toBe([$new->id, $old->id])
        ->and($props['hidden'][0])->toMatchArray([
            'itemType' => 'prescription', 'itemId' => $new->item_id, 'hiddenFrom' => ['id' => $f['salma']->id, 'name' => 'Salma Ali'],
            'unhideUrl' => "/app/people/{$f['karimP']->id}/hidden-items/{$new->id}",
        ])
        ->and($props['hidden'][1]['hiddenFrom'])->toBeNull();

    $app = PeopleFixtures::api('GET', "/api/v1/profiles/{$f['karimP']->id}/sharing", headers: PeopleFixtures::app($f['karim']))->assertOk();
    expect(array_column($app->json('hidden'), 'id'))->toBe([$new->id, $old->id])
        ->and(array_keys($app->json('hidden.0')))->toBe(['id', 'item_type', 'item_id', 'hidden_from', 'hidden_at']);
});

it('refuses a wrong form on its field', function (array $change, string $field): void {
    $f = hidFamily();
    $form = array_replace(['item_type' => 'observation', 'item_id' => hidUuid()], $change);

    $answer = PeopleFixtures::api('POST', "/api/v1/profiles/{$f['karimP']->id}/hidden-items", $form, PeopleFixtures::app($f['karim']))->assertStatus(422);

    expect(array_keys($answer->json('errors')))->toBe([$field])->and(PrivacyRule::query()->count())->toBe(0);
})->with([
    'an unknown type' => [['item_type' => 'vault_items'], 'item_type'],
    'no type' => [['item_type' => null], 'item_type'],
    'a type that is no word' => [['item_type' => ['consult']], 'item_type'],
    'no item' => [['item_id' => null], 'item_id'],
    'an item that is no id' => [['item_id' => '12'], 'item_id'],
    'an adult that is no id' => [['hidden_from_user_id' => 'salma'], 'hidden_from_user_id'],
]);

it('names only somebody who could see the item: an adult of the family or a caregiver', function (string $who, bool $ok): void {
    $f = hidFamily();
    $id = match ($who) {
        'an adult', 'a locked adult', 'a closed adult' => $f['salma']->id,
        'a caregiver', 'a switched-off caregiver', 'a removed caregiver', 'a caregiver whose link ended' => $f['nasrin']->id,
        'oneself' => $f['karim']->id,
        'a stranger' => PeopleFixtures::patient('Stranger')[0]->id,
        'nobody' => hidUuid(),
    };
    if ($who === 'a removed caregiver') {
        DB::table('persons')->where('user_id', $id)->update(['deleted_at' => CarbonImmutable::now()]);
    }
    if ($who === 'a caregiver whose link ended') {
        DB::table('caregiver_links')->where('caregiver_user_id', $id)->update(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now(), 'ended_by' => $f['karim']->id]);
    }
    // Off for now: the account may come back, and what is hidden today must be hidden then. A login is closed only together
    // with its request (003090), so the state comes from DeletionFixtures (review RW8F0, M2; confirmed by the lead).
    if ($who === 'a locked adult') {
        DB::table('users')->where('id', $id)->update(['status' => 'locked']);
    }
    if (in_array($who, ['a closed adult', 'a switched-off caregiver'], true)) {
        DeletionFixtures::off(Person::query()->where('user_id', $id)->sole());
    }

    $answer = PeopleFixtures::api('POST', "/api/v1/profiles/{$f['karimP']->id}/hidden-items",
        ['item_type' => 'observation', 'item_id' => hidUuid(), 'hidden_from_user_id' => $id], PeopleFixtures::app($f['karim']));

    if ($ok) {
        $answer->assertCreated();
        expect(PrivacyRule::query()->sole()->hidden_from_user_id)->toBe($id);
    } else {
        $answer->assertStatus(422)->assertJsonPath('code', 'hide_from_unknown');
        expect(array_keys($answer->json('errors')))->toBe(['hidden_from_user_id'])->and(PrivacyRule::query()->count())->toBe(0);
    }
})->with([
    'an adult' => ['an adult', true], 'a locked adult' => ['a locked adult', true], 'a closed adult' => ['a closed adult', true], 'a caregiver' => ['a caregiver', true],
    'a switched-off caregiver' => ['a switched-off caregiver', true], 'oneself' => ['oneself', false],
    'a stranger' => ['a stranger', false], 'nobody' => ['nobody', false], 'a caregiver whose profile was removed' => ['a removed caregiver', false],
    'a caregiver whose link ended' => ['a caregiver whose link ended', false],
]);

it('refuses one more rule than the cap, in words of its own', function (string $locale): void {
    $f = hidFamily();
    DB::table('privacy_rules')->insert(array_map(fn (): array => ['id' => hidUuid(), 'person_id' => $f['karimP']->id, 'item_type' => 'observation', 'item_id' => hidUuid()], range(1, HideItem::MAX_RULES)));

    PeopleFixtures::api('POST', "/api/v1/profiles/{$f['karimP']->id}/hidden-items", ['item_type' => 'observation', 'item_id' => hidUuid()], ['Accept-Language' => $locale] + PeopleFixtures::app($f['karim']))
        ->assertStatus(409)->assertJsonPath('code', 'hidden_list_full')->assertJsonPath('title', __('accounts_errors.hidden_list_full', [], $locale));

    expect(PrivacyRule::query()->count())->toBe(HideItem::MAX_RULES)
        ->and(__('accounts_errors.hidden_list_full', [], $locale))->not->toBeIn(['accounts_errors.hidden_list_full', __('accounts_errors.health_list_full', [], $locale)]);
})->with(['bn', 'en']);

it('answers 404 to everyone who does not manage the person, and changes nothing', function (string $who, string $side): void {
    $f = hidFamily();
    $rule = hidRule($f['karimP'], from: $f['salma']);
    $caller = match ($who) {
        'a stranger' => PeopleFixtures::patient('Stranger')[0],
        'an adult they share with' => $f['salma'],
        'a caregiver' => $f['nasrin'],
        'a caregiver with act_for' => ActingFor::asCaregiver($f['karimP'], ['bookings', 'consults', 'prescriptions', 'vault_all', 'payments', 'act_for']),
    };
    $form = ['item_type' => 'observation', 'item_id' => hidUuid()];

    if ($side === 'web') {
        PeopleFixtures::web($caller, stepUp: true);
        PeopleFixtures::form('post', "/app/people/{$f['karimP']->id}/hidden-items", $form)->assertNotFound();
        PeopleFixtures::form('delete', "/app/people/{$f['karimP']->id}/hidden-items/{$rule->id}")->assertNotFound();
    } else {
        $headers = PeopleFixtures::app($caller, stepUp: true);
        PeopleFixtures::api('POST', "/api/v1/profiles/{$f['karimP']->id}/hidden-items", $form, $headers)->assertNotFound();
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$f['karimP']->id}/hidden-items/{$rule->id}", headers: $headers)->assertNotFound();
    }

    expect(PrivacyRule::query()->pluck('id')->all())->toBe([$rule->id])->and(AccessFixtures::audits('privacy_rule.hidden'))->toBe([]);
})->with(['a stranger', 'an adult they share with', 'a caregiver', 'a caregiver with act_for'])->with(['web', 'app']);

it('lets no other account kind and no guest in', function (string $role): void {
    $f = hidFamily();
    $rule = hidRule($f['karimP']);
    $urls = ["/app/people/{$f['karimP']->id}/hidden-items", "/api/v1/profiles/{$f['karimP']->id}/hidden-items"];
    $form = ['item_type' => 'observation', 'item_id' => hidUuid()];
    if ($role === 'guest') {
        expect(PeopleFixtures::form('post', $urls[0], $form)->getStatusCode())->toBeIn([302, 303, 401, 409]);
        PeopleFixtures::api('POST', $urls[1], $form)->assertUnauthorized();
        PeopleFixtures::api('DELETE', "{$urls[1]}/{$rule->id}")->assertUnauthorized();
    } else {
        $caller = FactorsFixtures::user([$role]);
        PeopleFixtures::web($caller, stepUp: true);
        expect(PeopleFixtures::form('post', $urls[0], $form)->getStatusCode())->toBeIn([302, 303, 403, 404])
            ->and(PeopleFixtures::form('delete', "{$urls[0]}/{$rule->id}")->getStatusCode())->toBeIn([302, 303, 403, 404]);
        $headers = ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($caller, ['app:patient'])];
        PeopleFixtures::api('POST', $urls[1], $form, $headers)->assertForbidden();
        PeopleFixtures::api('DELETE', "{$urls[1]}/{$rule->id}", headers: $headers)->assertForbidden();
    }

    expect(PrivacyRule::query()->pluck('id')->all())->toBe([$rule->id]);
})->with(['guest', 'OPS', 'DOC']);

it('tells the other modules inside the transaction, in ids only', function (): void {
    $f = hidFamily();
    $itemId = hidUuid();
    $heard = [];
    $outside = DB::transactionLevel();
    hidStepUp(true);
    foreach ([ItemHidden::class, ItemShown::class] as $event) {
        Event::listen($event, function (object $told) use (&$heard): void {
            $heard[] = ['event' => class_basename($told), 'level' => DB::transactionLevel(), 'rules' => PrivacyRule::query()->count(), 'data' => get_object_vars($told)];
        });
    }

    $rule = app(HideItem::class)->handle($f['karim'], $f['karimP']->id, 'consult', $itemId, $f['salma']->id);
    app(UnhideItem::class)->handle($f['karim'], $f['karimP']->id, $rule->id);

    $data = ['personId' => $f['karimP']->id, 'itemType' => 'consult', 'itemId' => $itemId, 'hiddenFromUserId' => $f['salma']->id];
    expect(array_column($heard, 'event'))->toBe(['ItemHidden', 'ItemShown'])
        ->and(array_column($heard, 'rules'))->toBe([1, 0])
        ->and(array_column($heard, 'data'))->toBe([$data, $data])
        ->and(min(array_column($heard, 'level')))->toBeGreaterThan($outside);
});

it('undoes the hide, and the showing again, when a listener of another module fails', function (): void {
    $f = hidFamily();
    $rule = hidRule($f['karimP']);
    $fail = function (): void {
        throw new RuntimeException('the share could not be ended');
    };
    Event::listen(ItemHidden::class, $fail);
    hidStepUp(true);
    Event::listen(ItemShown::class, $fail);

    expect(fn () => app(HideItem::class)->handle($f['karim'], $f['karimP']->id, 'consult', hidUuid()))->toThrow(RuntimeException::class)
        ->and(fn () => app(UnhideItem::class)->handle($f['karim'], $f['karimP']->id, $rule->id))->toThrow(RuntimeException::class);

    expect(PrivacyRule::query()->pluck('id')->all())->toBe([$rule->id])
        ->and(AccessFixtures::audits('privacy_rule.hidden'))->toBe([])->and(AccessFixtures::audits('privacy_rule.removed'))->toBe([]);
});

/*
 * PrivacyFilter: what the later modules ask.
 */

/** Three measurements of Karim: one hidden from everyone, one from Salma, one open. @return array{all: Observation, salma: Observation, open: Observation} */
function hidThree(array $f): array
{
    $rows = array_combine(['all', 'salma', 'open'], [...Observation::factory()->count(3)->create(['person_id' => $f['karimP']->id])->all()]);
    hidRule($f['karimP'], 'observation', $rows['all']->id);
    hidRule($f['karimP'], 'observation', $rows['salma']->id, $f['salma']);
    // Rules that are about something else: the same id as another type, and another person's rule.
    hidRule($f['karimP'], 'consult', $rows['open']->id);
    hidRule($f['tuni'], 'observation', $rows['open']->id);
    app()->forgetScopedInstances();

    return $rows;
}

/** The names of the measurements the viewer gets, asked three ways that must agree: the list of ids, the scope, one by one. */
function hidSees(User $viewer, Person $person, array $rows): array
{
    $filter = app(PrivacyFilter::class);
    $ids = array_map(fn (Observation $row): string => $row->id, $rows);
    try {
        $byIds = array_diff($ids, $filter->hiddenIds($viewer, $person->id, 'observation'));
    } catch (NotFoundHttpException) {
        $byIds = [];
    }
    $byScope = array_intersect($ids, Observation::query()->withoutHiddenFor($viewer, $person->id)->pluck('id')->all());
    $byOne = array_filter($ids, fn (string $id): bool => ! $filter->hides($viewer, $person->id, 'observation', $id));

    expect(array_keys($byScope))->toBe(array_keys($byIds))->and(array_keys($byOne))->toBe(array_keys($byIds));

    return array_keys($byIds);
}

it('gives each viewer the same answer as a list of ids, as a query scope and for one item', function (string $who, array $sees): void {
    $f = hidFamily();
    $rows = hidThree($f);
    [$stranger] = PeopleFixtures::patient('Stranger');
    $viewer = $f[$who] ?? $stranger;

    expect(hidSees($viewer, $f['karimP'], $rows))->toBe($sees);
})->with([
    'the person' => ['karim', ['all', 'salma', 'open']],
    'the adult it is hidden from' => ['salma', ['open']],
    'a caregiver' => ['nasrin', ['salma', 'open']],
    'a stranger' => ['stranger', []],
]);

it('knows a hidden item by its id in capital letters too', function (): void {
    $f = hidFamily();
    $rows = hidThree($f);
    $filter = app(PrivacyFilter::class);

    expect($filter->hides($f['salma'], $f['karimP']->id, 'observation', strtoupper($rows['all']->id)))->toBeTrue()
        ->and($filter->hides($f['salma'], $f['karimP']->id, 'observation', strtoupper($rows['open']->id)))->toBeFalse();
});

it('shows a dependant\'s hidden items to a manager and marks them; nobody else learns that something is hidden', function (): void {
    $f = hidFamily();
    $rows = array_combine(['hidden', 'open'], [...Observation::factory()->count(2)->create(['person_id' => $f['tuni']->id])->all()]);
    hidRule($f['tuni'], 'observation', $rows['hidden']->id, $f['salma']);
    PeopleFixtures::share($f['tuni'], $f['salma'], ['vault_all']);
    $filter = app(PrivacyFilter::class);

    expect(hidSees($f['karim'], $f['tuni'], $rows))->toBe(['hidden', 'open'])
        ->and($filter->markedIds($f['karim'], $f['tuni']->id, 'observation'))->toBe([$rows['hidden']->id])
        ->and(hidSees($f['salma'], $f['tuni'], $rows))->toBe(['open'])
        ->and($filter->markedIds($f['salma'], $f['tuni']->id, 'observation'))->toBe([]);
});

it('hides everything when it cannot tell: an unknown type or table, a person who is not there, a basis that ended', function (string $case): void {
    $f = hidFamily();
    $row = hidThree($f)['open'];
    $filter = app(PrivacyFilter::class);
    [$viewer, $personId, $type] = match ($case) {
        'an unknown type' => [$f['karim'], $f['karimP']->id, 'observations'],
        'no person' => [$f['karim'], hidUuid(), 'observation'],
        'no person id' => [$f['karim'], 'karim', 'observation'],
        'an erased person' => [$f['karim'], $f['karimP']->id, 'observation'],
        'a removed person' => [$f['karim'], $f['karimP']->id, 'observation'],
        'a caregiver whose link ended' => [$f['nasrin'], $f['karimP']->id, 'observation'],
    };
    match ($case) {
        'an erased person' => DB::table('persons')->where('id', $personId)->update(['erased_at' => CarbonImmutable::now()]),
        'a removed person' => DB::table('persons')->where('id', $personId)->update(['deleted_at' => CarbonImmutable::now()]),
        'a caregiver whose link ended' => DB::table('caregiver_links')->where('caregiver_user_id', $f['nasrin']->id)->update(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now(), 'ended_by' => $f['karim']->id]),
        default => null,
    };

    expect(fn () => $filter->hiddenIds($viewer, $personId, $type))->toThrow(NotFoundHttpException::class)
        ->and($filter->hides($viewer, $personId, $type, $row->id))->toBeTrue()
        ->and($filter->markedIds($viewer, $personId, $type))->toBe([]);
    if ($case !== 'an unknown type') {
        expect(Observation::query()->withoutHiddenFor($viewer, $personId)->count())->toBe(0);
    }
})->with(['an unknown type', 'no person', 'no person id', 'an erased person', 'a removed person', 'a caregiver whose link ended']);

it('hides everything of a table that is no item type, and of another person', function (): void {
    $f = hidFamily();
    hidThree($f);
    Observation::factory()->create(['person_id' => $f['tuni']->id]);
    $notAnItem = new class extends Model
    {
        use ModuleRecord;

        protected $table = 'person_allergies';
    };
    DB::table('person_allergies')->insert(['id' => hidUuid(), 'person_id' => $f['karimP']->id, 'substance' => 'Penicillin', 'severity' => 'mild', 'source' => 'patient', 'recorded_by' => $f['karim']->id]);

    expect($notAnItem->newQuery()->count())->toBe(1)
        ->and($notAnItem->newQuery()->withoutHiddenFor($f['karim'], $f['karimP']->id)->count())->toBe(0)
        // The scope names the person itself, so a list that forgot its own WHERE still holds one person's rows.
        ->and(Observation::query()->withoutHiddenFor($f['karim'], $f['karimP']->id)->distinct()->pluck('person_id')->all())->toBe([$f['karimP']->id]);
});

it('holds when the query has an OR already: no hidden item and no other person\'s item gets in by it', function (string $first): void {
    $f = hidFamily();
    $rows = hidThree($f);
    $foreign = Observation::factory()->create(['person_id' => $f['tuni']->id]);

    $got = Observation::query()->where('id', $first === 'a hidden item' ? $rows['all']->id : $foreign->id)->orWhere('id', $rows['open']->id)
        ->withoutHiddenFor($f['salma'], $f['karimP']->id)->pluck('id')->all();

    expect($got)->toBe([$rows['open']->id]);
})->with(['a hidden item', 'an item of another person']);

it('shows nothing to somebody without a basis, also when the query has an OR already', function (): void {
    $f = hidFamily();
    $rows = hidThree($f);
    [$stranger] = PeopleFixtures::patient('Stranger');

    expect(Observation::query()->where('id', $rows['open']->id)->orWhere('id', $rows['salma']->id)->withoutHiddenFor($stranger, $f['karimP']->id)->count())->toBe(0);
});

it('has one door: nothing outside PrivacyFilter can put the filter on a query without the grouping', function (): void {
    expect((new ReflectionMethod(PrivacyFilter::class, 'apply'))->isPrivate())->toBeTrue();
});

it('finds the rules of a list by an index', function (): void {
    $f = hidFamily();
    hidThree($f);
    $query = Observation::query()->withoutHiddenFor($f['salma'], $f['karimP']->id);

    $plan = DB::transaction(function () use ($query): string {
        DB::statement('SET LOCAL enable_seqscan = off');

        return implode("\n", array_map(fn (object $row): string => (string) current((array) $row), DB::select('EXPLAIN '.$query->toSql(), $query->getBindings())));
    });

    expect($plan)->toMatch('/privacy_rules_(unique|item_index)/')->not->toContain('Seq Scan on privacy_rules');
});
