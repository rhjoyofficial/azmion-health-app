<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use Illuminate\Support\Facades\DB;
use Tests\Support\SettingsFixtures;

/*
 * The settings page and a value that needs a second person (plan-WP-13 decision 47): the save is taken as a request, said as such and not
 * as a fault of the value; pressed again, the field says that one waits.
 */

const SECOND_PERSON_URL = '/admin/settings/money.two_person_threshold_taka';

beforeEach(function (): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $this->body = ['value' => 5000, 'scope' => 'global', 'scopeId' => null, 'effectiveFrom' => null, 'expectedVersion' => 0, 'reason' => 'The limit is too low.'];
});

it('says that the change waits for a second person, and changes nothing', function (): void {
    $save = fn () => $this->withHeaders(SettingsFixtures::inertia(url(SECOND_PERSON_URL)))->put(SECOND_PERSON_URL, $this->body)->assertStatus(303);

    $save()->assertSessionHasNoErrors()->assertSessionHas('inertia.flash_data.toast', ['type' => 'info', 'message' => Words::get('payment_errors.second_person_needed')]);
    $save()->assertSessionHasErrors(['value' => Words::get('payment_errors.waits_already')]);

    expect(DB::table('money_approvals')->where('kind', 'setting_value')->where('status', 'pending')->count())->toBe(1)
        ->and(DB::table('settings')->where('key', 'money.two_person_threshold_taka')->count())->toBe(0);
});

it('takes no later day for it', function (): void {
    $this->putJson(SECOND_PERSON_URL, [...$this->body, 'effectiveFrom' => '2027-02-01 10:00'])->assertUnprocessable();
    expect(DB::table('money_approvals')->count())->toBe(0);
});
