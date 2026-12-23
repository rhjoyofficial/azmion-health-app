<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Tests\Support\DeletionFixtures;

/*
 * Person::open(): the one place that says who can be shown or picked. Removed, erased and
 * switched-off people (CR-28) are not.
 */

it('leaves out the removed and the erased and nobody else', function (): void {
    $open = [Person::factory()->create(), Person::factory()->dependant()->create()];
    Person::factory()->create(['deleted_at' => CarbonImmutable::now()]);
    Person::factory()->create(['erased_at' => CarbonImmutable::now()]);
    Person::factory()->dependant()->create(['deleted_at' => CarbonImmutable::now(), 'erased_at' => CarbonImmutable::now()]);

    expect(Person::query()->open()->pluck('id')->all())->toEqualCanonicalizing([$open[0]->id, $open[1]->id]);
});

it('holds beside other conditions and in a subquery', function (): void {
    $kept = Person::factory()->create(['display_name' => 'Karim Ali']);
    Person::factory()->create(['display_name' => 'Karim Ali', 'deleted_at' => CarbonImmutable::now()]);
    $other = Person::factory()->create(['display_name' => 'Salma Ali']);

    expect(Person::query()->open()->where(fn ($q) => $q->where('display_name', 'Karim Ali')->orWhere('display_name', 'Nobody'))->pluck('id')->all())->toBe([$kept->id])
        ->and(Person::query()->whereNotIn('id', Person::query()->open()->select('id'))->count())->toBe(1)
        ->and($other->exists)->toBeTrue();
});

it('leaves out the switched-off, an adult and a dependant, and nobody whose deletion is only asked or was given up (CR-28)', function (): void {
    $asked = Person::factory()->create();
    DeletionFixtures::asked($asked, $asked->user()->firstOrFail());
    $kept = Person::factory()->create();
    DeletionFixtures::asked($kept, $kept->user()->firstOrFail(), ['status' => 'cancelled']);
    DeletionFixtures::off(Person::factory()->create());
    DeletionFixtures::off(Person::factory()->dependant()->create());

    expect(Person::query()->open()->pluck('id')->all())->toEqualCanonicalizing([$asked->id, $kept->id])
        ->and(Person::query()->from('persons')->whereIn('id', Person::query()->open()->select('id'))->count())->toBe(2);
});
