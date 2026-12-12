<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Roles and permissions (spec/02 M01, spec/03 section 2). Two columns beyond spec/02 (plan-WP-03 decision 3):
 * roles.code (PAT, DOC ... as spec/03 and the settings write them) and roles.account_kind (which login kind may
 * hold the role; NULL only for the dependant profile, which has no login). A trigger refuses a role on the wrong
 * kind of account (spec/02 users: "checked by the role-grant Action and a trigger on user_roles").
 * The 15 system roles are inserted here (code and FKs depend on them); the permission catalogue comes in WP-07.
 * Turning two-step back on when a role outside `two_step.roles_may_disable` is granted is the GrantRole
 * Action's job (WP-07, plan-WP-03 decision 5): a trigger cannot write a valid audit row.
 */
return new class extends Migration
{
    /** code => [key, account kind, English name, Bangla name] (spec/03 section 2). */
    private const array SYSTEM_ROLES = [
        'PAT' => ['patient', 'patient', 'Patient', 'রোগী'],
        'FAD' => ['family_adult', 'patient', 'Family adult', 'পরিবারের প্রাপ্তবয়স্ক সদস্য'],
        'DEP' => ['dependant', null, 'Dependant', 'নির্ভরশীল সদস্য'],
        'CG' => ['caregiver', 'patient', 'Caregiver', 'পরিচর্যাকারী'],
        'DOC' => ['doctor', 'doctor', 'Doctor', 'ডাক্তার'],
        'DUT' => ['duty_doctor', 'doctor', 'Duty doctor', 'ডিউটি ডাক্তার'],
        'SUP' => ['duty_supervisor', 'doctor', 'Duty supervisor', 'ডিউটি সুপারভাইজার'],
        'HW' => ['health_worker', 'staff', 'Health worker', 'স্বাস্থ্যকর্মী'],
        'PU' => ['partner_user', 'partner', 'Partner user', 'পার্টনার ব্যবহারকারী'],
        'OPS' => ['operations', 'staff', 'Operations', 'অপারেশনস'],
        'FIN' => ['finance', 'staff', 'Finance', 'ফাইন্যান্স'],
        'CE' => ['content_editor', 'staff', 'Content editor', 'কনটেন্ট এডিটর'],
        'ML' => ['medical_lead', 'staff', 'Medical lead', 'মেডিকেল লিড'],
        'ADM' => ['admin', 'staff', 'Admin', 'অ্যাডমিন'],
        'APR' => ['approver', 'staff', 'Approver', 'অনুমোদনকারী'],
    ];

    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('key')->unique();
            $table->text('code')->unique();
            $table->text('account_kind')->nullable();
            $table->text('name_en');
            $table->text('name_bn');
            $table->boolean('is_system');
            $table->boolean('has_login');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('key')->unique();
            $table->text('module');
            $table->text('description');
            $table->boolean('touches_health_data');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->foreignUuid('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignUuid('permission_id')->index()->constrained('permissions')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('user_roles', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('role_id')->index()->constrained('roles')->restrictOnDelete();
            $table->text('scope_type')->nullable();
            $table->uuid('scope_id')->nullable();
            $table->foreignUuid('granted_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE roles
                ADD CONSTRAINT roles_account_kind_check CHECK (account_kind IS NULL OR account_kind IN ('patient','doctor','partner','staff')),
                ADD CONSTRAINT roles_login_kind_check CHECK (has_login = (account_kind IS NOT NULL));
            ALTER TABLE permissions
                ADD CONSTRAINT permissions_module_check CHECK (module ~ '^M(0[1-9]|1[0-6])$');
            ALTER TABLE user_roles
                ADD CONSTRAINT user_roles_scope_type_check CHECK (scope_type IS NULL OR scope_type IN ('partner','speciality','area')),
                ADD CONSTRAINT user_roles_scope_pair_check CHECK ((scope_type IS NULL) = (scope_id IS NULL));

            CREATE UNIQUE INDEX user_roles_active_unique ON user_roles (user_id, role_id, scope_type, scope_id)
                NULLS NOT DISTINCT WHERE revoked_at IS NULL;
            -- Q: load a user's roles at login.
            CREATE INDEX user_roles_user_active_index ON user_roles (user_id) WHERE revoked_at IS NULL;

            -- A role may only be held by a login of its kind; a role without login (dependant) by nobody.
            CREATE OR REPLACE FUNCTION user_roles_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                role_kind text;
                role_login boolean;
                role_code text;
                user_kind text;
            BEGIN
                -- A revoked grant needs no kind match; restoring one (revoked_at back to NULL) is checked again.
                IF NEW.revoked_at IS NOT NULL THEN
                    RETURN NEW;
                END IF;
                -- FOR SHARE on both rows: a kind change of the role or the user in flight is waited for, then re-read.
                SELECT account_kind, has_login, code INTO role_kind, role_login, role_code FROM roles WHERE id = NEW.role_id FOR SHARE;
                SELECT account_kind INTO user_kind FROM users WHERE id = NEW.user_id FOR SHARE;
                IF NOT role_login THEN
                    RAISE EXCEPTION 'role % has no login and cannot be granted', role_code USING ERRCODE = 'check_violation';
                END IF;
                IF role_kind IS DISTINCT FROM user_kind THEN
                    RAISE EXCEPTION 'role % needs a % account, user is %', role_code, role_kind, user_kind
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER user_roles_kind_guard BEFORE INSERT OR UPDATE OF user_id, role_id, revoked_at ON user_roles
                FOR EACH ROW EXECUTE FUNCTION user_roles_kind_guard();

            -- The kind of a login with active roles cannot change under them.
            CREATE OR REPLACE FUNCTION users_kind_change_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.account_kind IS DISTINCT FROM OLD.account_kind
                   AND EXISTS (SELECT 1 FROM user_roles WHERE user_id = NEW.id AND revoked_at IS NULL) THEN
                    RAISE EXCEPTION 'user % holds active roles; its account kind cannot change', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER users_kind_change_guard BEFORE UPDATE OF account_kind ON users
                FOR EACH ROW EXECUTE FUNCTION users_kind_change_guard();

            -- The kind or login flag of a role cannot change while active users hold it (verifier round 1).
            CREATE OR REPLACE FUNCTION roles_kind_change_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.account_kind, NEW.has_login) IS DISTINCT FROM (OLD.account_kind, OLD.has_login)
                   AND EXISTS (SELECT 1 FROM user_roles WHERE role_id = NEW.id AND revoked_at IS NULL) THEN
                    RAISE EXCEPTION 'role % is held by active users; its account kind and login flag cannot change', NEW.code
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER roles_kind_change_guard BEFORE UPDATE OF account_kind, has_login ON roles
                FOR EACH ROW EXECUTE FUNCTION roles_kind_change_guard();
            SQL);

        foreach (self::SYSTEM_ROLES as $code => [$key, $kind, $nameEn, $nameBn]) {
            DB::table('roles')->insert([
                'key' => $key, 'code' => $code, 'account_kind' => $kind, 'name_en' => $nameEn, 'name_bn' => $nameBn,
                'is_system' => true, 'has_login' => $kind !== null,
            ]);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS users_kind_change_guard ON users');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        DB::unprepared('DROP FUNCTION IF EXISTS user_roles_kind_guard(); DROP FUNCTION IF EXISTS users_kind_change_guard(); DROP FUNCTION IF EXISTS roles_kind_change_guard();');
    }
};
