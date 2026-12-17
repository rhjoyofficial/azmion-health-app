<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Core kit reference data (WP-02). Each tool owns one seeder in database/seeders/Core/ and adds ONE line here.
 * Safe to run twice: every sub-seeder upserts by its natural key.
 */
final class CoreSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            Core\SettingDefinitionSeeder::class,
            Core\ChartOfAccountsSeeder::class,
            Core\NotificationTemplateSeeder::class,
            Core\AiVendorSeeder::class,
        ]);
    }
}
