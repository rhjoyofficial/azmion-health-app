<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Reference data only (plan-WP-05 decision 21): `php artisan db:seed` may run in any environment, so it never creates
 * a login (the starter kit's "Test User" with a fixed password is gone). Test logins come from `php artisan
 * sample:seed` (local and testing only).
 */
final class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        // Settings definitions, chart of accounts, notification templates, AI vendors.
        $this->call(CoreSeeder::class);
        $this->call(Admin\AreaSeeder::class);
        // The permission catalogue and the seed grants of the 15 roles (plan-WP-07 decision 32, R21).
        $this->call(Foundation\PermissionCatalogueSeeder::class);
        // The two sign-up consent documents (plan-WP-07 decision 37).
        $this->call(Accounts\ConsentDocumentSeeder::class);
        // The general form before a consult (plan-WP-12 decision 27).
        $this->call(Booking\IntakeTemplateSeeder::class);
        // The values a person may type, each with its one unit (plan-WP-18, migration 018010).
        $this->call(Vault\ObservationTypeSeeder::class);
    }
}
