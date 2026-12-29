<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\ObjectPath;
use Carbon\CarbonImmutable;

/*
 * The two places of a doctor's files (plan-WP-11 decisions 13 and 18): a credential document lies encrypted in the
 * vault bucket but belongs to no patient, the photo lies in public media.
 */

const WP11K_DOCTOR = '0193f2a0-0000-7000-8000-00000000d0c1';
const WP11K_FILE = '0193f2a0-0000-7000-8000-0000000000fa';

it('keeps a credential document encrypted in the vault bucket, under the doctor, with no owner person', function (): void {
    $path = ObjectPath::doctorCredential(strtoupper(WP11K_DOCTOR));

    expect($path->bucket)->toBe(Bucket::Vault)
        ->and($path->bucket->encryption())->toBe(Encryption::Envelope)
        ->and($path->ownerPersonId)->toBeNull()
        ->and($path->key(WP11K_FILE, CarbonImmutable::parse('2027-01-31 23:30:00', 'UTC')))
        ->toBe('doctor-credentials/'.WP11K_DOCTOR.'/'.WP11K_FILE);
});

it('keeps the photo in public media, under the doctor', function (): void {
    $path = ObjectPath::doctorPhoto(strtoupper(WP11K_DOCTOR));

    expect($path->bucket)->toBe(Bucket::PublicMedia)
        ->and($path->ownerPersonId)->toBeNull()
        ->and($path->key(WP11K_FILE, CarbonImmutable::parse('2027-01-31 23:30:00', 'UTC')))
        ->toBe('doctors/'.WP11K_DOCTOR.'/'.WP11K_FILE);
});

it('refuses a doctor id or a file id that is no uuid', function (Closure $make): void {
    expect($make)->toThrow(InvalidArgumentException::class, 'uuids only');
})->with([
    'a credential path that climbs' => [fn () => ObjectPath::doctorCredential('../persons')],
    'an empty doctor' => [fn () => ObjectPath::doctorCredential('')],
    'a photo path that climbs' => [fn () => ObjectPath::doctorPhoto('../../brand')],
    'a photo named by a person' => [fn () => ObjectPath::doctorPhoto(WP11K_DOCTOR)->key('me.jpg', CarbonImmutable::parse('2027-01-01'))],
]);
