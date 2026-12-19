<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\ScopeTargetController;
use App\Modules\Admin\Http\Controllers\SettingHistoryController;
use App\Modules\Admin\Http\Controllers\SettingsController;
use App\Modules\Admin\Http\Middleware\SettingStepUp;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use Illuminate\Support\Facades\Route;

// Group A (settings): AD-32, AD-33 and the scope picker (plan-WP-09 routes table, decisions 3 to 11 and 46).
// {setting} is a setting key in its dotted form only, so the own-account pages of WP-07 under /admin/settings/
// (security, devices, pin, totp, ...) and scope-targets never match it; it binds the SettingDefinition (404 if none).
// The list and the picker open for any of the six settings keys (`can_any:`); each key's page and writes go through
// SettingDefinitionPolicy (404 for a key the person may not see at all, 403 where it is listed without that right).
// Every route names the admin surface (`surface` default), so the request speaks the staff language (UiPreferences).

$anySettingsKey = 'can_any:'.implode(',', SettingDefinitionPolicy::READ_KEYS);
$dottedKey = '[a-z0-9_]+(\.[a-z0-9_]+)+';

Route::prefix('admin/settings')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle'])
    ->name('admin.settings.')
    ->where(['setting' => $dottedKey])
    ->group(function () use ($anySettingsKey): void {
        Route::get('/', [SettingsController::class, 'index'])->middleware([$anySettingsKey, 'throttle:api'])->defaults('surface', 'admin')->name('index');
        Route::get('scope-targets/{type}', ScopeTargetController::class)->middleware([$anySettingsKey, 'throttle:api'])->defaults('surface', 'admin')->name('scope-targets');

        Route::get('{setting}', [SettingsController::class, 'show'])->middleware(['can:view,setting', 'throttle:api'])->defaults('surface', 'admin')->name('show');
        Route::get('{setting}/history', SettingHistoryController::class)->middleware(['can:history,setting', 'throttle:api'])->defaults('surface', 'admin')->name('history');
        Route::post('{setting}/preview', [SettingsController::class, 'preview'])->middleware(['can:update,setting', 'throttle:api'])->defaults('surface', 'admin')->name('preview');
        Route::put('{setting}', [SettingsController::class, 'update'])->middleware(['can:update,setting', SettingStepUp::class, 'throttle:api'])->defaults('surface', 'admin')->name('update');
        Route::delete('{setting}/overrides/{scope}/{scopeId}', [SettingsController::class, 'clear'])
            ->middleware(['can:update,setting', SettingStepUp::class, 'throttle:api'])->whereUuid('scopeId')->defaults('surface', 'admin')->name('clear');
        Route::post('{setting}/scheduled/{change}/cancel', [SettingsController::class, 'cancel'])
            ->middleware(['can:update,setting', SettingStepUp::class, 'throttle:api'])->whereUuid('change')->defaults('surface', 'admin')->name('cancel');
    });
