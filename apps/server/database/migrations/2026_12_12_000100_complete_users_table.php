<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * users gets its spec/02 columns (M01). One login = one account kind (RT-17): the same phone may hold one
 * account of each kind, so uniqueness is per (phone_hash, account_kind) and (email, account_kind).
 * The starter kit's sign-in columns (name, password, remember_token, email_verified_at, two_factor_*) stay
 * until WP-07 replaces sign-in (plan-WP-03 decision 6); RT-18 "no password column" is met there.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users
                ADD COLUMN account_kind text NOT NULL DEFAULT 'patient',
                ADD COLUMN phone_enc text NULL,
                ADD COLUMN phone_hash bytea NULL,
                ADD COLUMN pin_hash text NULL,
                ADD COLUMN locale text NOT NULL DEFAULT 'bn',
                ADD COLUMN digits text NOT NULL DEFAULT 'latin',
                ADD COLUMN low_data_mode boolean NOT NULL DEFAULT false,
                ADD COLUMN large_text boolean NOT NULL DEFAULT false,
                ADD COLUMN two_factor_required boolean NOT NULL DEFAULT true,
                ADD COLUMN status text NOT NULL DEFAULT 'active',
                ADD COLUMN erased_at timestamptz(6) NULL,
                ADD COLUMN consent_check_due boolean NOT NULL DEFAULT false,
                ADD COLUMN last_login_at timestamptz(6) NULL,
                ADD COLUMN closed_at timestamptz(6) NULL,
                ADD COLUMN is_sample boolean NOT NULL DEFAULT false;

            -- The kind is always chosen by the code that creates the login; the default only filled existing rows.
            ALTER TABLE users ALTER COLUMN account_kind DROP DEFAULT;

            -- Email: case-blind, optional (patients sign in by phone), unique per account kind.
            ALTER TABLE users DROP CONSTRAINT users_email_unique;
            ALTER TABLE users ALTER COLUMN email TYPE citext, ALTER COLUMN email DROP NOT NULL;

            -- The starter kit's display name lives on until WP-07; the person's real name is persons.display_name.
            ALTER TABLE users ALTER COLUMN name DROP NOT NULL, ALTER COLUMN password DROP NOT NULL;

            -- Common columns as spec/02 section 1 (the starter kit made them nullable).
            UPDATE users SET created_at = now() WHERE created_at IS NULL;
            UPDATE users SET updated_at = now() WHERE updated_at IS NULL;
            ALTER TABLE users
                ALTER COLUMN created_at SET DEFAULT now(), ALTER COLUMN created_at SET NOT NULL,
                ALTER COLUMN updated_at SET DEFAULT now(), ALTER COLUMN updated_at SET NOT NULL;

            ALTER TABLE users
                ADD CONSTRAINT users_account_kind_check CHECK (account_kind IN ('patient','doctor','partner','staff')),
                ADD CONSTRAINT users_locale_check CHECK (locale IN ('bn','en')),
                ADD CONSTRAINT users_digits_check CHECK (digits IN ('latin','bangla')),
                ADD CONSTRAINT users_status_check CHECK (status IN ('active','locked','closed','erased')),
                ADD CONSTRAINT users_contact_check CHECK (status = 'erased' OR phone_hash IS NOT NULL OR email IS NOT NULL),
                ADD CONSTRAINT users_erased_check CHECK (status <> 'erased' OR (phone_hash IS NULL AND pin_hash IS NULL)),
                -- Beyond spec/02, same meaning: an erased login keeps no phone or email at all (RT-11 tombstone).
                ADD CONSTRAINT users_erased_contact_check CHECK (status <> 'erased' OR (phone_enc IS NULL AND email IS NULL AND erased_at IS NOT NULL)),
                ADD CONSTRAINT users_phone_pair_check CHECK ((phone_enc IS NULL) = (phone_hash IS NULL)),
                ADD CONSTRAINT users_phone_hash_check CHECK (phone_hash IS NULL OR octet_length(phone_hash) = 32);

            -- Q: OTP sign-in by phone (one account per phone per kind, RT-17).
            CREATE UNIQUE INDEX users_phone_hash_kind_unique ON users (phone_hash, account_kind) WHERE phone_hash IS NOT NULL;
            -- Q: staff and doctor sign-in by email.
            CREATE UNIQUE INDEX users_email_kind_unique ON users (email, account_kind) WHERE email IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS users_email_kind_unique;
            DROP INDEX IF EXISTS users_phone_hash_kind_unique;
            ALTER TABLE users
                DROP CONSTRAINT users_account_kind_check, DROP CONSTRAINT users_locale_check,
                DROP CONSTRAINT users_digits_check, DROP CONSTRAINT users_status_check,
                DROP CONSTRAINT users_contact_check, DROP CONSTRAINT users_erased_check,
                DROP CONSTRAINT users_erased_contact_check, DROP CONSTRAINT users_phone_pair_check,
                DROP CONSTRAINT users_phone_hash_check;
            ALTER TABLE users
                ALTER COLUMN created_at DROP NOT NULL, ALTER COLUMN created_at DROP DEFAULT,
                ALTER COLUMN updated_at DROP NOT NULL, ALTER COLUMN updated_at DROP DEFAULT;
            -- Rows without a name, password or email cannot go back to the starter shape: refuse rather than invent.
            ALTER TABLE users ALTER COLUMN name SET NOT NULL, ALTER COLUMN password SET NOT NULL;
            ALTER TABLE users ALTER COLUMN email TYPE varchar(255), ALTER COLUMN email SET NOT NULL;
            ALTER TABLE users ADD CONSTRAINT users_email_unique UNIQUE (email);
            ALTER TABLE users
                DROP COLUMN account_kind, DROP COLUMN phone_enc, DROP COLUMN phone_hash, DROP COLUMN pin_hash,
                DROP COLUMN locale, DROP COLUMN digits, DROP COLUMN low_data_mode, DROP COLUMN large_text,
                DROP COLUMN two_factor_required, DROP COLUMN status, DROP COLUMN erased_at,
                DROP COLUMN consent_check_due, DROP COLUMN last_login_at, DROP COLUMN closed_at, DROP COLUMN is_sample;
            SQL);
    }
};
