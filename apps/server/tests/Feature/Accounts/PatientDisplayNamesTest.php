<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Models\User;
use App\Modules\Accounts\Support\PatientDisplayNames;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 45: the names of patient accounts, tagged for the base's display-name contract. The list that
 * shows them (who opened my record) is in AccessLogPageTest; the routing between kinds in the base's DisplayNamesTest.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('names a patient by their own person on a page and in a trail, and never by a dependant', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::dependant(PeopleFixtures::group($person), 'Tuni');

    expect(app(AccountDisplayName::class)->for($user))->toBe('Karim Ali')
        ->and(app(AuditActorLabels::class)->labels([['user_id' => $user->id, 'role' => 'FAD']]))->toBe(['Karim Ali']);
});

it('names nobody whose profile was removed or erased', function (string $column): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    DB::table('persons')->where('id', $person->id)->update([$column => CarbonImmutable::now()]);

    expect(app(PatientDisplayNames::class)->namesFor([$user->id]))->toBe([])
        ->and(app(AuditActorLabels::class)->labels([['user_id' => $user->id, 'role' => 'PAT']]))->not->toBe(['Karim Ali']);
})->with(['deleted_at', 'erased_at']);

it('still names somebody who is switched off: they may come back, and the row in other pages stays with the name (decision 51)', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    DeletionFixtures::off($person, $user);

    expect(app(PatientDisplayNames::class)->namesFor([$user->id]))->toBe([$user->id => 'Karim Ali'])
        ->and(app(AuditActorLabels::class)->labels([['user_id' => $user->id, 'role' => 'PAT']]))->toBe(['Karim Ali']);
});

it('tags exactly one resolver for patient accounts', function (): void {
    $kinds = array_map(fn (DisplayNamesForKind $names): string => $names->kind(), iterator_to_array(app()->tagged(DisplayNamesForKind::TAG), false));

    expect(array_count_values($kinds)['patient'] ?? 0)->toBe(1)
        ->and(app(PatientDisplayNames::class)->kind())->toBe('patient');
});

it('reads a whole page of names in one query and leaves out an account without a person', function (): void {
    $users = array_map(fn (int $i): User => PeopleFixtures::patient("Patient {$i}")[0], range(1, 5));
    $nameless = User::factory()->withPhone('+8801712345678')->create();
    $names = app(PatientDisplayNames::class);
    DB::enableQueryLog();
    DB::flushQueryLog();

    $found = $names->namesFor([...array_map(fn (User $user): string => $user->id, $users), $nameless->id]);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and($found)->toHaveCount(5)
        ->and($found[$users[2]->id])->toBe('Patient 3')
        ->and($found)->not->toHaveKey($nameless->id)
        ->and($names->namesFor([]))->toBe([])
        ->and(app(AccountDisplayName::class)->for($nameless))->toBe('*******678');
});
