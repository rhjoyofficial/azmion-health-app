<?php

declare(strict_types=1);

use App\Core\Settings\Models\SettingChange;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 verifier round 2, finding R2-L2: the settings save (PUT /admin/settings/{key}) and preview
 * (POST /admin/settings/{key}/preview) answered 500 "Array to string conversion" when `scope` came as an array:
 * SettingValueRequest's after-validation closure cast the input to a string even when the `string` rule had already
 * failed. Writes are validated and answer 4xx with a reason (plan-WP-09 routes table): now 422 on `scope`, nothing
 * written. The other fields that closure reads (scopeId, effectiveFrom) and the ones the routes cast after validation
 * (reason, expectedVersion) already answered 422 as arrays: pins, so a later edit cannot bring the 500 back.
 */

const SETTING_FIELD_SHAPE_KEY = 'payments.platform_fee_bp';

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['ADM', 'ML'], stepUp: true);
});

/**
 * A save body the route takes, with $over on top.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function settingFieldShapeBody(array $over): array
{
    return [...['value' => 2500, 'scope' => 'global', 'scopeId' => null, 'effectiveFrom' => null, 'expectedVersion' => 0,
        'reason' => 'Dearer platform', 'confirmWarnings' => true], ...$over];
}

it('answers 422 on scope, not 500, when scope comes as an array, and saves nothing', function (string $route, array $scope): void {
    $url = '/admin/settings/'.SETTING_FIELD_SHAPE_KEY.($route === 'preview' ? '/preview' : '');
    $body = settingFieldShapeBody(['scope' => $scope]);

    $response = $route === 'preview' ? $this->postJson($url, $body) : $this->putJson($url, $body);

    $response->assertUnprocessable()->assertJsonValidationErrors('scope');
    expect(SettingChange::query()->count())->toBe(0);
})->with([
    'save' => 'save',
    'preview' => 'preview',
])->with([
    'a list' => [['global']],
    'a map' => [['type' => 'speciality']],
    'an empty list' => [[]],
]);

it('answers 422 on the field when another field the request reads comes as an array (pins)', function (string $route, string $field, mixed $value): void {
    $url = '/admin/settings/'.SETTING_FIELD_SHAPE_KEY.($route === 'preview' ? '/preview' : '');
    $body = settingFieldShapeBody([$field => $value]);

    $response = $route === 'preview' ? $this->postJson($url, $body) : $this->putJson($url, $body);

    $response->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(SettingChange::query()->count())->toBe(0);
})->with([
    'save' => 'save',
    'preview' => 'preview',
])->with([
    'scopeId' => ['scopeId', ['a']],
    'effectiveFrom' => ['effectiveFrom', ['2027-02-01 10:00']],
    'expectedVersion' => ['expectedVersion', [0]],
]);

it('answers 422 on reason when the save sends it as an array (pin)', function (): void {
    $this->putJson('/admin/settings/'.SETTING_FIELD_SHAPE_KEY, settingFieldShapeBody(['reason' => ['a', 'b']]))
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    expect(SettingChange::query()->count())->toBe(0);
});

it('still saves and previews a scope sent as a string (control)', function (): void {
    $this->postJson('/admin/settings/'.SETTING_FIELD_SHAPE_KEY.'/preview', settingFieldShapeBody([]))->assertOk();
    $this->putJson('/admin/settings/'.SETTING_FIELD_SHAPE_KEY, settingFieldShapeBody([]))->assertStatus(303);

    expect(SettingChange::query()->count())->toBe(1);
});
