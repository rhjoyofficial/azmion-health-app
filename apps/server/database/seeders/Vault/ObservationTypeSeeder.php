<?php

declare(strict_types=1);

namespace Database\Seeders\Vault;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps `observation_types` equal to `database/data/observation-types.php` (plan-WP-18, migration 018010), at every deploy. A code or a unit
 * that left the file is switched off first, so a new unit can take its place; the values and the rules that name the old one keep it.
 */
final class ObservationTypeSeeder extends Seeder
{
    private const array COLUMNS = ['code', 'unit', 'label_bn', 'label_en', 'value_group', 'plausible_min', 'plausible_max', 'age_dependent', 'danger_limits'];

    public function run(): void
    {
        /** @var list<array{code: string, unit: string}&array<string, mixed>> $types */
        $types = require database_path('data/observation-types.php');
        DB::transaction(function () use ($types): void {
            $kept = array_map(fn (array $type): string => "{$type['code']}|{$type['unit']}", $types);
            foreach (DB::table('observation_types')->where('is_active', true)->get(['id', 'code', 'unit']) as $row) {
                if (! in_array("{$row->code}|{$row->unit}", $kept, true)) {
                    DB::table('observation_types')->where('id', $row->id)->update(['is_active' => false, 'updated_at' => now()]);
                }
            }
            foreach ($types as $index => $type) {
                DB::table('observation_types')->updateOrInsert(
                    ['code' => $type['code'], 'unit' => $type['unit']],
                    [...array_intersect_key($type, array_flip(self::COLUMNS)), 'sort_order' => $index + 1, 'is_active' => true, 'updated_at' => now()],
                );
            }
        });
    }
}
