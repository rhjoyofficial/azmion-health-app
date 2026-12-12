<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One row per sample:seed / sample:reset run (spec/02 M01 sample_data_runs, FR-FND-11, FR-FND-15, RT-07).
 * Written ONLY by those artisan commands; no HTTP route writes it (the admin web reads it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sample_data_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('action');
            $table->text('seed_version');
            $table->timestampTz('started_at', 6);
            $table->timestampTz('finished_at', 6)->nullable();
            $table->text('status');
            $table->jsonb('counts')->nullable();
            $table->text('logins_file')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE sample_data_runs
                ADD CONSTRAINT sample_data_runs_action_check CHECK (action IN ('seed','reset')),
                ADD CONSTRAINT sample_data_runs_status_check CHECK (status IN ('running','ok','failed')),
                -- A run has an end time exactly when it has ended.
                ADD CONSTRAINT sample_data_runs_finished_check CHECK ((status = 'running') = (finished_at IS NULL));
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_data_runs');
    }
};
