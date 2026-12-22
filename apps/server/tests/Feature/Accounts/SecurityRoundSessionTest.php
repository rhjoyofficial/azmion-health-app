<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, M4: a refused form keeps nothing secret in the session store. Laravel flashes what was typed
 * as "old input" until the next request; a NID, an address, a phone number or a code must never be a second copy there,
 * nor a word about someone's health (review RW8AF, F4), nor a name, a birth date or a text somebody wrote about a person
 * (review RW8AF2, finding 4: the forms of the data requests, the number moves and the staff pages).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** Everything the session store holds after the last request, as text. */
function srsSession(): string
{
    return (string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE);
}

it('keeps no NID, address, phone or code in the session after a refused form', function (string $method, string $path, array $data, array $secrets): void {
    [$user, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person);
    PeopleFixtures::web($user, stepUp: true);

    $url = str_replace(['{person}', '{group}', '{id}'], [$person->id, $group->id, '019fffff-0000-7000-8000-000000000000'], $path);
    $answer = PeopleFixtures::form($method, $url, $data);

    expect(PeopleFixtures::errors($answer))->not->toBe([]);
    foreach ($secrets as $secret) {
        expect(srsSession())->not->toContain($secret);
    }
})->with([
    'a wrong NID' => ['put', '/app/people/{person}/identity', ['nid' => '19901234567', 'address' => 'House 7, Barguna'], ['19901234567', 'House 7']],
    'a right NID with a too long address' => ['put', '/app/people/{person}/identity', ['nid' => '1990123456789', 'address' => str_repeat('House 7 ', 50)], ['1990123456789', 'House 7']],
    'an adult invitation' => ['post', '/app/family/{group}/invitations', ['phone' => '01711000321', 'confirmed' => false, 'relationship' => 'spouse'], ['01711000321']],
    'a caregiver invitation' => ['post', '/app/people/{person}/caregivers', ['phone' => '01711000321', 'confirmed' => true, 'scopes' => ['nothing'], 'end_preset_days' => null], ['01711000321']],
    'an answer to an invitation' => ['post', '/app/invitations/{id}/accept', ['code' => '482913', 'ticks' => 'none', 'versions' => 'none'], ['482913']],
    'a wrong allergy (F4)' => ['post', '/app/people/{person}/allergies', ['substance' => 'Penicillin', 'generic_name' => 'Amoxicillin', 'reaction' => 'Swollen face', 'severity' => 'deadly'], ['Penicillin', 'Amoxicillin', 'Swollen face', 'deadly']],
    'a wrong condition (F4)' => ['post', '/app/people/{person}/conditions', ['condition' => 'Hepatitis B', 'onset_date' => '31/12/2098', 'status' => 'dormant'], ['Hepatitis B', '2098', 'dormant']],
    'a profile with a blood group (F4)' => ['put', '/app/people/{person}/profile', ['name' => '', 'blood_group' => 'AB-'], ['AB-']],
    'a profile with a wrong name and birth date' => ['put', '/app/people/{person}/profile', ['name' => 'Rahima 007', 'birth_date' => '31/12/2098'], ['Rahima 007', '2098']],
    'a PIN change' => ['put', '/app/settings/pin', ['current_pin' => '482913', 'pin' => '739164', 'pin_confirmation' => ''], ['482913', '739164']],
]);

it('keeps no PIN, code, ticket, name, number, health word or written text of any web form as old input, and still keeps an ordinary field', function (): void {
    $secret = ['nid', 'address', 'phone', 'code', 'pin', 'pin_confirmation', 'current_pin', 'old_code', 'new_code', 'totp_code', 'recovery_code', 'ticket',
        'substance', 'generic_name', 'reaction', 'severity', 'condition', 'onset_date', 'status', 'blood_group',
        'old_phone', 'details', 'note', 'outcome', 'reason', 'name', 'birth_date'];
    Route::post('srs-probe', fn () => request()->validate(['missing' => 'required']))->middleware('web');

    $this->post('srs-probe', ['relationship' => 'spouse', ...array_fill_keys($secret, '482913')])->assertSessionHasErrors('missing');

    expect(session('_old_input'))->toBe(['relationship' => 'spouse']);
});
