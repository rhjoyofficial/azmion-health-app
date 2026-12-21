<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;

/*
 * plan-WP-08 decision 34 (review R19): legal holds. Step 1 builds the one reader, LegalHolds::blocks(): true when a
 * live hold names the person or any consult of that person. The four callers (erasure, own-account merge, evidence
 * purge, export prune) and the admin routes come with their groups and add their cases here.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('blocks nothing for a person without a hold', function (): void {
    $person = Person::factory()->create();

    expect(app(LegalHolds::class)->blocks($person->id))->toBeFalse();
});

it('blocks a person under a live hold, and no longer once the hold is released', function (): void {
    $person = Person::factory()->create();
    $admin = User::factory()->kind('staff')->create();
    $hold = LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $admin->id]);

    expect(app(LegalHolds::class)->blocks($person->id))->toBeTrue();

    $hold->forceFill(['released_by' => $admin->id, 'released_at' => CarbonImmutable::now(), 'release_reason' => 'The court order was lifted'])->save();

    expect(app(LegalHolds::class)->blocks($person->id))->toBeFalse();
});

it('blocks a person when a live hold names one of their consults, and not another person', function (): void {
    $consult = Consult::factory()->create();
    $other = Person::factory()->create();
    LegalHold::factory()->onConsult($consult->id)->create();

    expect(app(LegalHolds::class)->blocks((string) $consult->person_id))->toBeTrue()
        ->and(app(LegalHolds::class)->blocks($other->id))->toBeFalse();
});

it('makes a valid hold with its factory (a person hold by default, a reason of at least 20 characters)', function (): void {
    $hold = LegalHold::factory()->create();

    expect($hold->person_id)->not->toBeNull()
        ->and($hold->consult_id)->toBeNull()
        ->and(mb_strlen($hold->reason))->toBeGreaterThanOrEqual(20)
        ->and($hold->released_at)->toBeNull();
});
