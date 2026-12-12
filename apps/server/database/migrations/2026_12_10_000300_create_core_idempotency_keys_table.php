<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Idempotency-Key memory (spec/02 M01 idempotency_keys, spec/05 section 1.6). Written only by the Idempotency
 * middleware; rows past expires_at are pruned by model:prune (routes/console.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // The unique key below starts with user_id, so it also serves as the FK index.
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('key');
            $table->text('route');
            $table->binary('request_hash');
            $table->smallInteger('response_status')->nullable();
            $table->jsonb('response_body')->nullable();
            $table->timestampTz('locked_until')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at')->default(DB::raw('now()'));
            $table->timestampTz('updated_at')->default(DB::raw('now()'));

            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
