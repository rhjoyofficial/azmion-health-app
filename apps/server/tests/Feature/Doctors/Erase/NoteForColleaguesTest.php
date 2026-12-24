<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\UserDataSection;
use Tests\Support\ApplyFixtures;

/*
 * `check_note` holds two texts for two readers (plan-WP-11 decision 16, R9): the reason of a refused document is written to
 * the doctor, the note on any other is for colleagues, and the form of the reviewer says so. The copy of the doctor's own
 * data keeps that promise.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
});

it('gives the doctor the reason of a refused document and no note that was written for colleagues', function (): void {
    $doctor = ApplyFixtures::doctor();
    ApplyFixtures::paper($doctor, 'nid', 'rejected', ['check_note' => 'The photo is cut off']);
    ApplyFixtures::paper($doctor, 'degree_certificate', 'verified', ['check_note' => 'MARKER-VERIFIED']);
    ApplyFixtures::paper($doctor, 'background', 'expired', ['check_note' => 'MARKER-EXPIRED']);
    $section = collect(app(PersonDataRegistry::class)->userSections())->sole(fn (UserDataSection $one): bool => $one->key() === 'doctors.profile');

    $data = $section->exportForUser($doctor->user_id);

    expect(array_column($data['documents'], 'check_note', 'type'))->toEqual(['nid' => 'The photo is cut off', 'degree_certificate' => null, 'background' => null])
        ->and(json_encode($data, JSON_THROW_ON_ERROR))->not->toContain('MARKER-');
});
