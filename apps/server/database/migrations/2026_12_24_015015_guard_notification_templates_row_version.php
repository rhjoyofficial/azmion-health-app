<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;

/*
 * The row version of a message text cannot be forgotten (plan-WP-15 decision 19): the page of a text sends back the number it showed,
 * and a save or a publish from an old page is refused. See App\Core\Database\RowVersion.
 */
return new class extends Migration
{
    public function up(): void
    {
        RowVersion::guard('notification_templates');
    }

    public function down(): void
    {
        RowVersion::unguard('notification_templates');
    }
};
