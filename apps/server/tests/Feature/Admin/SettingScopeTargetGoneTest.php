<?php

declare(strict_types=1);

use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingChange;
use App\Core\Ui\Words;
use App\Modules\Admin\Http\Requests\Settings\SaveSettingRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 security review 19 Dec (review-B item 2): a role deleted between the save's validation and its write. The
 * target was there when the form request looked, the delete committed, and the write meets the database guard
 * `settings_scope_target_guard` (SQLSTATE 23503). The admin gets the same answer as for a target that is missing at
 * validation (422 on scopeId, words admin_settings.error.no_target), never a 500, and nothing is written.
 */

const SCOPE_GONE_KEY = 'sessions.staff_idle_minutes';

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    $this->role = AccessFixtures::customRole('FIN', 'FINGONE');
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    // The validation has passed (the role is there); the delete lands before the write.
    $roleId = $this->role->id;
    $this->app->afterResolving(SaveSettingRequest::class, function () use ($roleId): void {
        DB::table('roles')->where('id', $roleId)->delete();
    });
    $this->body = ['value' => 20, 'scope' => 'role', 'scopeId' => $this->role->id, 'effectiveFrom' => null,
        'expectedVersion' => 0, 'reason' => 'Shorter idle time for finance'];
});

it('answers an Inertia save with the missing target words on scopeId when the role went between validation and write', function (): void {
    $url = '/admin/settings/'.SCOPE_GONE_KEY;

    $this->withHeaders(SettingsFixtures::inertia(url($url)))->put($url, $this->body)
        ->assertStatus(303)
        ->assertSessionHasErrors(['scopeId' => Words::get('admin_settings.error.no_target')]);

    expect(DB::table('roles')->where('id', $this->role->id)->exists())->toBeFalse()
        ->and(Setting::query()->where('scope_id', $this->role->id)->count())->toBe(0)
        ->and(SettingChange::query()->where('scope_id', $this->role->id)->count())->toBe(0);
});

it('answers a JSON save with 422 on scopeId, not a 500 with SQL', function (): void {
    $response = $this->putJson('/admin/settings/'.SCOPE_GONE_KEY, $this->body);

    $response->assertUnprocessable()->assertJsonValidationErrors(['scopeId' => Words::get('admin_settings.error.no_target')]);
    expect((string) $response->getContent())->not->toContain('SQLSTATE')
        ->and(Setting::query()->where('scope_id', $this->role->id)->count())->toBe(0);
});
