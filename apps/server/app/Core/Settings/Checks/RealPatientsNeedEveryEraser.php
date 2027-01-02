<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\DataRights\PersonDataMap;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Some tables that could hold data of a person have no export and no eraser yet, because nothing writes there (plan-WP-26 part 9).
 * `system.sample_mode` = false is refused while one of them holds a row: real patients begin only where everything can be deleted.
 */
final readonly class RealPatientsNeedEveryEraser implements CrossSettingCheck
{
    public function __construct(private PersonDataMap $map) {}

    public function keys(): array
    {
        return ['system.sample_mode'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $filled = $value === false ? array_filter($this->map->openTables(), fn (string $table): bool => DB::table($table)->exists()) : [];

        return $filled === [] ? null : 'cannot be switched off while these tables hold rows that nothing could delete for a person: '.implode(', ', $filled);
    }
}
