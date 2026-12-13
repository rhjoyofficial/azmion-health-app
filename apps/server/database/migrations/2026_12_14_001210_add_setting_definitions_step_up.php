<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * setting_definitions.needs_step_up (plan-WP-05 decision 17, widened by review R10; spec change): spec/08 says money
 * and role settings need a fresh second step to change, but the table had no place to say which. The settings
 * catalogue sets it per definition; the WP-09 settings editor reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('setting_definitions', function (Blueprint $table): void {
            $table->boolean('needs_step_up')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('setting_definitions', function (Blueprint $table): void {
            $table->dropColumn('needs_step_up');
        });
    }
};
