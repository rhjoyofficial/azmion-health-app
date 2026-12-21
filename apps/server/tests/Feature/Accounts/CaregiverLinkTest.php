<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\CaregiverLink;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * plan-WP-08 decisions 21 and 22: a caregiver link is an invitation with scopes, accepted by the caregiver, with an
 * optional end date. Step 1 adds the casts of the link's new columns (valid_until, ended_by); the invite, accept,
 * change and end Actions add their cases here.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('reads the end date of a link as a time and names who ended it', function (): void {
    $ender = FactorsFixtures::user(['PAT']);
    $link = CaregiverLink::factory()->active()->create(['valid_until' => CarbonImmutable::now()->addDays(30)]);
    $link->forceFill(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now(), 'ended_by' => $ender->id])->save();
    $fresh = $link->refresh();

    expect($fresh->valid_until)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->valid_until->equalTo(CarbonImmutable::now()->addDays(30)))->toBeTrue()
        ->and($fresh->ended_by)->toBe($ender->id);
});
