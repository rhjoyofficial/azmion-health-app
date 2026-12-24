<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\MayDestroy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * plan-WP-18 decision 53: the one question before the Vault destroys anything, for one person and as a condition of a list.
 * Both forms must give one answer in every case.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [, $this->person] = PeopleFixtures::patient();
    $this->item = VaultFixtures::item($this->person);
});

/** The answer of both forms; the list in both kinds of query. @return array{one: bool, model: bool, table: bool} */
function mdtAnswers(VaultItem $item): array
{
    return [
        'one' => app(MayDestroy::class)->for($item->person_id),
        'model' => MayDestroy::onlyFree(VaultItem::query()->whereKey($item->id), 'vault_items.person_id')->exists(),
        'table' => MayDestroy::onlyFree(DB::table('vault_items')->where('id', $item->id), 'vault_items.person_id')->exists(),
    ];
}

it('lets go what nobody holds', function (): void {
    [, $other] = PeopleFixtures::patient('Kamal Hossain');
    LegalHold::factory()->create(['person_id' => $other->id]);

    expect(mdtAnswers($this->item))->toBe(['one' => true, 'model' => true, 'table' => true]);
});

it('holds everything while a reason stands, and lets it go after', function (Closure $begin, Closure $end): void {
    $reason = $begin($this->person);
    expect(mdtAnswers($this->item))->toBe(['one' => false, 'model' => false, 'table' => false]);

    $end($reason);
    expect(mdtAnswers($this->item))->toBe(['one' => true, 'model' => true, 'table' => true]);
})->with([
    'a hold on the person' => [
        fn (Person $person) => LegalHold::factory()->create(['person_id' => $person->id]),
        fn (LegalHold $hold) => $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => CarbonImmutable::now(), 'release_reason' => 'The court order was lifted'])->save(),
    ],
    'a hold on a consult of the person' => [
        fn (Person $person) => LegalHold::factory()->onConsult(Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id])->id])->id)->create(),
        fn (LegalHold $hold) => $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => CarbonImmutable::now(), 'release_reason' => 'The court order was lifted'])->save(),
    ],
    'a switched-off account' => [
        fn (Person $person) => DeletionFixtures::off($person),
        fn (Model $request) => $request->forceFill(['status' => 'cancelled'])->save(),
    ],
]);
