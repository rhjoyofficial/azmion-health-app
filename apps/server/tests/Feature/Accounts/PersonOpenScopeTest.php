<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;

/*
 * Person::open(): the one place that says who can be shown or picked. Removed and erased people are not; group F adds the
 * switched-off ones (CR-28) in the scope and a case here.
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
