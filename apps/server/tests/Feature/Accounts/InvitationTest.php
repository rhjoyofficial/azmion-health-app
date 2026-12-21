<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Modules\Accounts\Models\AccountInvitation;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;

/*
 * plan-WP-08 decision 14: one invitation table for the three kinds. Step 1 builds the model and its factory; the
 * invitation Actions and routes (create, accept with the code, decline, cancel, expiry) add their cases here.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('makes a valid pending invitation of each kind with its factory', function (string $state, string $kind): void {
    $invitation = AccountInvitation::factory()->{$state}()->create()->refresh();

    expect($invitation->kind)->toBe($kind)
        ->and($invitation->status)->toBe('pending')
        ->and(strlen((string) $invitation->phone_hash))->toBe(32)
        ->and($invitation->phone_last3)->toMatch('/\A\d{3}\z/')
        ->and($invitation->expires_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($invitation->code_attempts)->toBe(0);
})->with([
    'family adult' => ['familyAdult', 'family_adult'],
    'caregiver' => ['caregiver', 'caregiver'],
    'own account' => ['ownAccount', 'own_account'],
]);

it('casts the phone hash and the code hash as raw bytes and the scopes as a list', function (): void {
    $phoneHash = BlindIndex::of(BlindIndex::PHONE, '+8801711000123');
    $invitation = AccountInvitation::factory()->caregiver(['bookings', 'payments'])->create(['phone_hash' => $phoneHash, 'phone_last3' => '123']);
    $code = InviteCodeMac::newCode();
    $invitation->forceFill(['invite_code_hash' => InviteCodeMac::of($invitation->id, $code)])->save();
    $fresh = $invitation->refresh();

    expect($fresh->phone_hash)->toBe($phoneHash)
        ->and(InviteCodeMac::matches($fresh->id, $code, $fresh->invite_code_hash))->toBeTrue()
        ->and($fresh->scopes)->toBe(['bookings', 'payments']);
});
