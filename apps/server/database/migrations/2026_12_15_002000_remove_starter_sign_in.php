<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-07 decision 3: nobody signs in with a password (spec/03 5.1, RT-18). The starter kit's sign-in columns on
 * users (name, password, remember_token, email_verified_at, two_factor_*) and its password_reset_tokens and passkeys
 * tables go. A person's name lives on persons.display_name (patients) and doctors (doctors); staff names come in
 * WP-09. The second step lives in user_two_factor (WP-03).
 *
 * down() puts the columns and tables back EMPTY and NULLABLE: the data is gone and is not restored. A rollback past
 * WP-05 is then refused by 2026_12_14_001900 down while any user lacks a name or password (run sample:reset first).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users
                DROP COLUMN name,
                DROP COLUMN password,
                DROP COLUMN remember_token,
                DROP COLUMN email_verified_at,
                DROP COLUMN two_factor_secret,
                DROP COLUMN two_factor_recovery_codes,
                DROP COLUMN two_factor_confirmed_at;
            DROP TABLE password_reset_tokens;
            DROP TABLE passkeys;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- Empty and nullable: the starter data is gone (see the header).
            ALTER TABLE users
                ADD COLUMN name varchar(255) NULL,
                ADD COLUMN email_verified_at timestamptz(6) NULL,
                ADD COLUMN password varchar(255) NULL,
                ADD COLUMN two_factor_secret text NULL,
                ADD COLUMN two_factor_recovery_codes text NULL,
                ADD COLUMN two_factor_confirmed_at timestamptz(6) NULL,
                ADD COLUMN remember_token varchar(100) NULL;
            CREATE TABLE password_reset_tokens (
                email varchar(255) PRIMARY KEY,
                token varchar(255) NOT NULL,
                created_at timestamptz(6) NULL
            );
            CREATE TABLE passkeys (
                id bigserial PRIMARY KEY,
                user_id uuid NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                name varchar(255) NOT NULL,
                credential_id varchar(255) NOT NULL UNIQUE,
                credential json NOT NULL,
                last_used_at timestamptz(6) NULL,
                created_at timestamptz(6) NULL,
                updated_at timestamptz(6) NULL
            );
            CREATE INDEX passkeys_user_id_index ON passkeys (user_id);
            SQL);
    }
};
