<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One row per stored object (spec/02 files, FR-FND-10): bucket + object key, never a URL. Written by FileStore.
 * owner_person_id gets its FK to persons in WP-03 (app/Core/README.md "FKs added later").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('files', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('bucket');
            $table->text('object_key');
            $table->text('mime');
            $table->bigInteger('size_bytes');
            $table->binary('sha256');
            $table->text('encryption');
            $table->text('wrapped_data_key')->nullable();
            $table->text('original_name_enc')->nullable();
            $table->uuid('owner_person_id')->nullable()->index();
            $table->foreignUuid('uploaded_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            $table->unique(['bucket', 'object_key']);
            // Q: duplicate upload check.
            $table->index('sha256');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE files
                ADD CONSTRAINT files_bucket_check CHECK (bucket IN
                    ('vault','clinical-docs','recordings','replay-cache','staging','exports','public-media','backups','health-videos')),
                ADD CONSTRAINT files_size_bytes_check CHECK (size_bytes >= 0),
                ADD CONSTRAINT files_encryption_check CHECK (encryption IN ('envelope','bucket','none')),
                ADD CONSTRAINT files_encryption_none_check CHECK (encryption <> 'none' OR bucket = 'public-media'),
                -- Beyond spec/02, same meaning: an envelope object without its key could never be read again,
                -- and a key on a plain object would be a lie.
                ADD CONSTRAINT files_wrapped_key_check CHECK ((encryption = 'envelope') = (wrapped_data_key IS NOT NULL)),
                ADD CONSTRAINT files_sha256_check CHECK (octet_length(sha256) = 32);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('files');
    }
};
