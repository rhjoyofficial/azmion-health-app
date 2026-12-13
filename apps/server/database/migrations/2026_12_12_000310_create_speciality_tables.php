<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M03 departments, specialities and the doctor-speciality link (spec/02 section 4, FR-DOC-06).
 * doctor_specialities is keyed by (doctor_id, speciality_id) as the spec says: no id column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('name_en')->unique();
            $table->text('name_bn');
            $table->smallInteger('sort');
            $table->boolean('is_active');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('specialities', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('department_id')->index()->constrained('departments')->restrictOnDelete();
            $table->text('slug')->unique();
            $table->text('name_en');
            $table->text('name_bn');
            $table->boolean('is_gp');
            $table->smallInteger('sort');
            $table->boolean('is_active');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('doctor_specialities', function (Blueprint $table): void {
            // The primary key (doctor_id, speciality_id) also serves the doctor_id foreign key.
            $table->foreignUuid('doctor_id')->constrained('doctors')->cascadeOnDelete();
            $table->foreignUuid('speciality_id')->constrained('specialities')->restrictOnDelete();
            $table->boolean('is_primary');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
            $table->primary(['doctor_id', 'speciality_id']);
            // Q: directory filter by speciality (also serves the speciality_id foreign key).
            $table->index(['speciality_id', 'doctor_id']);
        });

        DB::unprepared(<<<'SQL'
            -- One primary speciality per doctor.
            CREATE UNIQUE INDEX doctor_specialities_one_primary_unique ON doctor_specialities (doctor_id) WHERE is_primary;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_specialities');
        Schema::dropIfExists('specialities');
        Schema::dropIfExists('departments');
    }
};
