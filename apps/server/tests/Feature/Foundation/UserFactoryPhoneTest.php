<?php

declare(strict_types=1);

use App\Core\Phone\BdPhone;
use App\Models\User;

// UserFactory::withPhone() must draw only numbers BdPhone accepts: a test that texts a random factory number after
// commit otherwise throws InvalidPhone now and then (AdminStaffRoutesTest "reopens an invite", ChangeStaffPhoneTest).
it('draws only valid Bangladesh mobile numbers in withPhone', function (): void {
    $invalid = [];
    for ($i = 0; $i < 500; $i++) {
        $phone = User::factory()->withPhone()->make()->phone_enc;
        if (BdPhone::tryParse((string) $phone) !== $phone) {
            $invalid[] = $phone;
        }
    }

    expect($invalid)->toBe([]);
});
