<?php

declare(strict_types=1);

use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;

/*
 * Browser walk M2: "Delete this application" with a wrong PIN said nothing. The server refused rightly and the dialog reads
 * the right prop, but the page of the form did not send it, and each side had a green test that made up the other half.
 * So this one goes the whole way: a wrong PIN is sent, then the page the browser gets next is read.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    ApplyFixtures::templates(Erasing::KEPT, Erasing::FILES_LEFT);
});

it('says on the page that comes next that the PIN was wrong, once', function (): void {
    $doctor = Erasing::application('draft');
    ApplyFixtures::signIn($doctor);
    expect(ApplyFixtures::props('/console/application', 'console/application/form'))->toHaveKey('problem', null);

    ApplyFixtures::send('POST', '/console/application/withdraw', ['pin' => FactorsFixtures::OTHER_PIN])
        ->assertStatus(303)->assertRedirect('/console/application');

    $problem = ApplyFixtures::props('/console/application', 'console/application/form')['problem'];
    expect($problem)->toBeArray()
        ->and($problem['code'])->toBe('pin_invalid')
        ->and(Erasing::isErased($doctor))->toBeFalse()
        ->and(ApplyFixtures::props('/console/application', 'console/application/form')['problem'])->toBeNull();
});
