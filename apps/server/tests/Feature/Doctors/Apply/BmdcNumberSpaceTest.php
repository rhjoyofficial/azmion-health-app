<?php

declare(strict_types=1);

use Tests\Support\ApplyFixtures;
use Tests\Support\SignUpFixtures;

/*
 * Browser walk L7: a BMDC number typed with a space was refused with "write it as it stands on your certificate", which is
 * what the doctor had done. The refusal names the space when the space is all that is wrong.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($this->doctor);
    $this->save = function (string $number): ?string {
        ApplyFixtures::send('PUT', '/console/application/profile', [
            'name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn'], 'bio_bn' => '', 'bio_en' => '',
            'contact_phone' => '', 'bmdc_number' => $number,
        ])->assertStatus(303);

        return ApplyFixtures::errors()['bmdc_number'] ?? null;
    };
});

it('says that the space is the reason, and only then', function (string $typed, string $code): void {
    $before = $this->doctor->refresh()->bmdc_number;

    expect(($this->save)($typed))->toBe(ApplyFixtures::words($code))
        ->and($this->doctor->refresh()->bmdc_number)->toBe($before);
})->with([
    'a space inside' => ['SAMPLE 771', 'bmdc_has_space'],
    'two spaces, and Bangla digits' => ['SAMPLE-  ৭৭১', 'bmdc_has_space'],
    'a space and a wrong sign' => ['SAMPLE 77/1', 'bmdc_not_valid'],
    'a wrong sign alone' => ['SAMPLE/771', 'bmdc_not_valid'],
    'too short without the space' => ['1 2', 'bmdc_not_valid'],
    'nothing' => ['   ', 'bmdc_not_valid'],
]);

it('still takes spaces around the number', function (): void {
    expect(($this->save)('  SAMPLE-771 '))->toBeNull()
        ->and($this->doctor->refresh()->bmdc_number)->toBe('SAMPLE-771');
});

it('says it in the sign-up too', function (): void {
    auth()->logout();
    session()->flush();
    SignUpFixtures::proven();

    SignUpFixtures::register(['bmdc_number' => 'SAMPLE 90210'])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe(['bmdc_number' => ApplyFixtures::words('bmdc_has_space')]);
});

it('has words of its own in both languages', function (): void {
    expect(__('doctors.problem.bmdc_has_space', [], 'en'))->toContain('space')
        ->and(__('doctors.problem.bmdc_has_space', [], 'bn'))->toContain('ফাঁকা');
});
