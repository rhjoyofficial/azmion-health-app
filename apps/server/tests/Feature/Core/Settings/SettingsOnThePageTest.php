<?php

declare(strict_types=1);

use App\Core\Settings\Checks\RateLimitShape;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingsWithoutEffect;
use App\Modules\AI\Enums\AiKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * A switch without an effect is a lie (plan-WP-26 decision 4). What an admin can change on AD-32 is read by some code: its key stands
 * in app/, in the plan of the nightly deletion, or its last part is the name of a limit or of a vendor that code asks for. What nothing
 * reads yet stands in SettingsWithoutEffect and is on no page; the day code reads it, this test wants it back.
 */

/** Every PHP file under app/ without comments, without the list itself and without the checks of a save: to compare a value is no effect. */
function onPageCode(): string
{
    $code = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(app_path()) + 1));
        if ($file->getExtension() !== 'php' || $path === 'Core/Settings/SettingsWithoutEffect.php' || preg_match('#\A(Core/Settings/(Checks|Warnings)|Modules/\w+/Settings)/#', $path) === 1) {
            continue;
        }
        foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }
    }

    return $code;
}

/** @return list<string> the keys of the catalogue that some code reads */
function onPageRead(): array
{
    $code = onPageCode();
    $plan = (string) file_get_contents(database_path('data/retention-plan.php'));
    $vendors = array_map(fn (AiKind $kind): string => "ai.adapter.{$kind->adapter()}", AiKind::cases());
    $limits = array_map(fn (string $name): string => "rate_limits.{$name}", array_filter(RateLimitShape::LIMITERS,
        fn (string $name): bool => preg_match("/throttle:{$name}\\b|\\(\\s*'{$name}'\\s*[,)]|LIMITER = '{$name}';/", $code) === 1));

    return array_values(array_filter(array_column(require database_path('data/settings-catalogue.php'), 'key'),
        fn (string $key): bool => str_contains($code, "'{$key}'") || str_contains($plan, "'{$key}'") || in_array($key, [...$vendors, ...$limits], true)));
}

it('shows no setting that nothing reads, and hides none that something reads', function (): void {
    $keys = array_column(require database_path('data/settings-catalogue.php'), 'key');
    $read = onPageRead();

    expect(count($read))->toBeGreaterThan(350)
        ->and(array_values(array_diff($keys, $read, SettingsWithoutEffect::KEYS)))->toBe([], 'on the page, and no code reads them')
        ->and(array_values(array_intersect(SettingsWithoutEffect::KEYS, $read)))->toBe([], 'read now: take them out of SettingsWithoutEffect')
        ->and(array_values(array_diff(SettingsWithoutEffect::KEYS, $keys)))->toBe([], 'no such setting')
        ->and(SettingsWithoutEffect::KEYS)->toContain('consult.types', 'payments.gateway_fee_on_refund', 'support.first_reply_hours');
});

it('has no page, no history and no way to save for them, also for somebody who types the address', function (): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['ADM', 'ML'], stepUp: true);
    foreach (SettingsWithoutEffect::KEYS as $key) {
        $this->get("/admin/settings/{$key}")->assertNotFound();
        $this->get("/admin/settings/{$key}/history")->assertNotFound();
        $this->putJson("/admin/settings/{$key}", ['value' => 1, 'scope' => 'global', 'reason' => 'Try', 'expectedVersion' => 0])->assertNotFound();
    }

    // The word is searched in the keys and the labels; the row stands in the table, and the list does not say so.
    expect(SettingDefinition::query()->whereKey('support.first_reply_hours')->exists())->toBeTrue();
    $props = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/settings?filter[q]=first_reply')->assertOk()->json('props');
    expect($props['settings']['data'])->toBe([]);
});
