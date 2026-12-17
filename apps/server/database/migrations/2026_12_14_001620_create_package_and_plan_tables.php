<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M13 packages, plans, entitlements and claims (spec/02 section 14; FR-SVC-06, 07, 08): packages,
 * package_purchases, plans, corporate_accounts, plan_subscriptions, plan_members, entitlement_usages,
 * insurance_claims.
 *
 * Benefits (R3): services_benefits_valid() is the CHECK on packages.benefits, plans.benefits and both
 * benefits_snapshot columns: a JSON object whose every key ends `_count` (a whole number >= 1) or `_bp`
 * (a whole number 0 to 10000). entitlement_usages.benefit_key must be a `_count` key.
 *
 * package_purchases / plan_subscriptions (decision 10, R2)
 * - CHECK ends_on > starts_on. The period is read as [starts_on, ends_on) in Asia/Dhaka calendar days
 *   (ASSUMPTION, like fee_schedules' [valid_from, valid_to)).
 * - Composite FKs (decision 5): package_purchases (checkout_id, id) -> checkouts (id, purpose_id) and
 *   (checkout_id, person_id) -> checkouts (id, person_id); plan_subscriptions (checkout_id, id) -> checkouts
 *   (id, purpose_id).
 * - Created 'active'; package_purchases active -> expired | refunded, plan_subscriptions active -> expired |
 *   cancelled; final after that. Who, what, the benefits snapshot and the period never change (a purchase has no
 *   price column: the price lives in its checkout, which freezes once paid); a subscription's checkout is set once.
 *   DELETE and TRUNCATE refused.
 * - plan_subscriptions.holder_user_id -> users RESTRICT, not SET NULL (departure from decision 4): SET NULL would
 *   break the holder-or-company CHECK and the freeze; users are tombstoned, never deleted.
 *
 * plan_members (decision 10, R2)
 * - subscription_id, person_id and added_at never change; removed_at is set once, never back to NULL (a re-add is
 *   a new row); created active; removed_at not before added_at (decision 15); DELETE and TRUNCATE refused.
 * - Cap: adding a member makes a no-op UPDATE of the subscription (repo CLAUDE.md), then refuses when the
 *   subscription is not active or its active members pass plans.max_members. Removing a member also makes the
 *   no-op UPDATE, so a usage checking "is an active member" serialises with the removal.
 *
 * entitlement_usages (decision 10, R2, R3, R19)
 * - source_id has no FK by design (polymorphic, decision 4): the guard refuses a missing source.
 * - Composite FKs (decision 5): (booking_id, person_id) -> bookings (id, person_id), (service_order_id, person_id)
 *   -> service_orders (id, person_id). UNIQUE (id, booking_id) is the target of the lead's
 *   bookings.entitlement_usage_id FK (001900, DEFERRABLE, R20). One live usage per booking and per
 *   (service order, benefit) (partial UNIQUEs). Extra: a usage is for at most one booking or order; reversed_at not
 *   before used_at.
 * - Cap on INSERT (the only path: keys are frozen and reversed_at never goes back to NULL): a no-op UPDATE of the
 *   source row (package_purchases or plan_subscriptions), which must exist, be 'active' and cover today (Dhaka date
 *   of now(), the transaction time, R19); the person is the purchaser (package) or an active member (plan); the
 *   benefit key exists in the snapshot; live usages of that key stay within its count.
 * - Created live (reversed_at NULL); used_at may not lie in the future (R19; compared with clock_timestamp() plus
 *   one minute of clock skew between servers, because now() is the transaction start and a time the app reads
 *   after BEGIN is later: departure).
 * - DELETE and TRUNCATE refused.
 *
 * insurance_claims (decision 4, 15, R2, R13)
 * - booking_id and service_order_id get FKs (spec names none), as composite FKs to the claim's own person:
 *   (booking_id, person_id) -> bookings (id, person_id), (service_order_id, person_id) -> service_orders
 *   (id, person_id). document_file_ids is an array: no FK by design (decision 4); no NULL element.
 * - insurer_partner_id is a partner of kind 'insurer' (trigger; partners.kind is immutable, so no lock).
 * - CHECKs: approved_taka not above claimed_taka; approved, partly_approved and paid need approved_taka; extra: a
 *   claim past draft has submitted_at, a decided one has decided_at.
 * - Created 'draft'; draft -> submitted -> approved | partly_approved | rejected; approved | partly_approved ->
 *   paid. Person and insurer never change; once submitted the claimed amount, booking and order are frozen; once
 *   decided the approved amount and decision time are frozen. DELETE and TRUNCATE refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION services_benefits_valid(b jsonb) RETURNS boolean
            LANGUAGE sql IMMUTABLE AS $$
                SELECT jsonb_typeof(b) = 'object' AND NOT EXISTS (
                    SELECT 1 FROM jsonb_each(b) AS e(key, value)
                    WHERE NOT (
                        jsonb_typeof(e.value) = 'number' AND e.value::text ~ '^[0-9]+$' AND (
                            (e.key ~ '^[a-z][a-z0-9_]*_count$' AND e.value::text::numeric BETWEEN 1 AND 2147483647)
                            OR (e.key ~ '^[a-z][a-z0-9_]*_bp$' AND e.value::text::numeric BETWEEN 0 AND 10000))))
            $$;

            -- Today in Asia/Dhaka, the calendar the purchase and subscription dates are written in.
            CREATE OR REPLACE FUNCTION services_today() RETURNS date
            LANGUAGE sql STABLE AS $$
                SELECT (now() AT TIME ZONE 'Asia/Dhaka')::date
            $$;

            CREATE TABLE packages (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                code text NOT NULL,
                name_en text NOT NULL,
                name_bn text NOT NULL,
                price_taka bigint NOT NULL,
                validity_days smallint NOT NULL,
                benefits jsonb NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT packages_code_unique UNIQUE (code),
                CONSTRAINT packages_price_taka_check CHECK (price_taka >= 0),
                CONSTRAINT packages_validity_days_check CHECK (validity_days > 0),
                CONSTRAINT packages_benefits_check CHECK (services_benefits_valid(benefits))
            );

            CREATE TABLE package_purchases (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                person_id uuid NOT NULL,
                package_id uuid NOT NULL,
                checkout_id uuid NOT NULL,
                benefits_snapshot jsonb NOT NULL,
                starts_on date NOT NULL,
                ends_on date NOT NULL,
                status text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT package_purchases_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT package_purchases_package_id_foreign FOREIGN KEY (package_id) REFERENCES packages (id) ON DELETE RESTRICT,
                CONSTRAINT package_purchases_checkout_purpose_foreign FOREIGN KEY (checkout_id, id)
                    REFERENCES checkouts (id, purpose_id) ON DELETE RESTRICT,
                CONSTRAINT package_purchases_checkout_person_foreign FOREIGN KEY (checkout_id, person_id)
                    REFERENCES checkouts (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT package_purchases_benefits_snapshot_check CHECK (services_benefits_valid(benefits_snapshot)),
                CONSTRAINT package_purchases_period_check CHECK (ends_on > starts_on),
                CONSTRAINT package_purchases_status_check CHECK (status IN ('active','expired','refunded'))
            );
            -- Q: my packages (also serves the person_id foreign key).
            CREATE INDEX package_purchases_person_status_index ON package_purchases (person_id, status);
            CREATE INDEX package_purchases_package_id_index ON package_purchases (package_id);
            -- Serves both composite checkout FKs.
            CREATE INDEX package_purchases_checkout_id_index ON package_purchases (checkout_id);

            CREATE OR REPLACE FUNCTION package_purchases_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IN ('expired','refunded') THEN
                        RAISE EXCEPTION 'a package purchase is created active, not %', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.person_id, NEW.package_id, NEW.checkout_id, NEW.benefits_snapshot, NEW.starts_on, NEW.ends_on)
                   IS DISTINCT FROM (OLD.person_id, OLD.package_id, OLD.checkout_id, OLD.benefits_snapshot, OLD.starts_on, OLD.ends_on) THEN
                    RAISE EXCEPTION 'package purchase %: person, package, checkout, benefits snapshot and period never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (OLD.status = 'active' AND NEW.status IN ('expired','refunded')) THEN
                    RAISE EXCEPTION 'package purchase % may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER package_purchases_guard BEFORE INSERT OR UPDATE ON package_purchases
                FOR EACH ROW EXECUTE FUNCTION package_purchases_guard();

            CREATE TABLE plans (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL,
                code text NOT NULL,
                name_en text NOT NULL,
                name_bn text NOT NULL,
                price_taka bigint NOT NULL,
                period_days smallint NOT NULL,
                max_members smallint NOT NULL,
                benefits jsonb NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT plans_code_unique UNIQUE (code),
                CONSTRAINT plans_kind_check CHECK (kind IN ('family','corporate')),
                CONSTRAINT plans_price_taka_check CHECK (price_taka >= 0),
                CONSTRAINT plans_period_days_check CHECK (period_days > 0),
                CONSTRAINT plans_max_members_check CHECK (max_members > 0),
                CONSTRAINT plans_benefits_check CHECK (services_benefits_valid(benefits))
            );

            CREATE TABLE corporate_accounts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name text NOT NULL,
                contact_name text NULL,
                contact_phone text NULL,
                billing_note text NULL,
                is_sample boolean NOT NULL DEFAULT false,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now()
            );

            CREATE TABLE plan_subscriptions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                plan_id uuid NOT NULL,
                holder_user_id uuid NULL,
                corporate_account_id uuid NULL,
                checkout_id uuid NULL,
                benefits_snapshot jsonb NOT NULL,
                starts_on date NOT NULL,
                ends_on date NOT NULL,
                status text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT plan_subscriptions_plan_id_foreign FOREIGN KEY (plan_id) REFERENCES plans (id) ON DELETE RESTRICT,
                CONSTRAINT plan_subscriptions_holder_user_id_foreign FOREIGN KEY (holder_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT plan_subscriptions_corporate_account_id_foreign FOREIGN KEY (corporate_account_id)
                    REFERENCES corporate_accounts (id) ON DELETE RESTRICT,
                CONSTRAINT plan_subscriptions_checkout_purpose_foreign FOREIGN KEY (checkout_id, id)
                    REFERENCES checkouts (id, purpose_id) ON DELETE RESTRICT,
                CONSTRAINT plan_subscriptions_holder_check CHECK (num_nonnulls(holder_user_id, corporate_account_id) = 1),
                CONSTRAINT plan_subscriptions_benefits_snapshot_check CHECK (services_benefits_valid(benefits_snapshot)),
                CONSTRAINT plan_subscriptions_period_check CHECK (ends_on > starts_on),
                CONSTRAINT plan_subscriptions_status_check CHECK (status IN ('active','expired','cancelled'))
            );
            CREATE INDEX plan_subscriptions_plan_id_index ON plan_subscriptions (plan_id);
            -- Q: my plans (also serves the holder_user_id foreign key).
            CREATE INDEX plan_subscriptions_holder_index ON plan_subscriptions (holder_user_id, status) WHERE holder_user_id IS NOT NULL;
            CREATE INDEX plan_subscriptions_corporate_account_id_index ON plan_subscriptions (corporate_account_id)
                WHERE corporate_account_id IS NOT NULL;
            CREATE INDEX plan_subscriptions_checkout_id_index ON plan_subscriptions (checkout_id) WHERE checkout_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION plan_subscriptions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IN ('expired','cancelled') THEN
                        RAISE EXCEPTION 'a plan subscription is created active, not %', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.plan_id, NEW.holder_user_id, NEW.corporate_account_id, NEW.benefits_snapshot, NEW.starts_on, NEW.ends_on)
                   IS DISTINCT FROM (OLD.plan_id, OLD.holder_user_id, OLD.corporate_account_id, OLD.benefits_snapshot, OLD.starts_on, OLD.ends_on) THEN
                    RAISE EXCEPTION 'plan subscription %: plan, holder, company, benefits snapshot and period never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.checkout_id IS NOT NULL AND NEW.checkout_id IS DISTINCT FROM OLD.checkout_id THEN
                    RAISE EXCEPTION 'plan subscription %: its checkout is set once and never changes', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (OLD.status = 'active' AND NEW.status IN ('expired','cancelled')) THEN
                    RAISE EXCEPTION 'plan subscription % may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER plan_subscriptions_guard BEFORE INSERT OR UPDATE ON plan_subscriptions
                FOR EACH ROW EXECUTE FUNCTION plan_subscriptions_guard();

            CREATE TABLE plan_members (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                subscription_id uuid NOT NULL,
                person_id uuid NOT NULL,
                added_at timestamptz(6) NOT NULL,
                removed_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT plan_members_subscription_id_foreign FOREIGN KEY (subscription_id)
                    REFERENCES plan_subscriptions (id) ON DELETE CASCADE,
                CONSTRAINT plan_members_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT plan_members_removed_check CHECK (removed_at IS NULL OR removed_at >= added_at)
            );
            -- One active row per person in a subscription (spec); also serves the member cap count.
            CREATE UNIQUE INDEX plan_members_active_unique ON plan_members (subscription_id, person_id) WHERE removed_at IS NULL;
            -- Serves the subscription_id foreign key for removed rows too.
            CREATE INDEX plan_members_subscription_id_index ON plan_members (subscription_id);
            -- Q: the plans I am covered by (also serves the person_id foreign key).
            CREATE INDEX plan_members_person_id_index ON plan_members (person_id);

            CREATE OR REPLACE FUNCTION plan_members_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.removed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'a plan member is created active (removed_at NULL), not already removed'
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.subscription_id, NEW.person_id, NEW.added_at) IS DISTINCT FROM (OLD.subscription_id, OLD.person_id, OLD.added_at) THEN
                    RAISE EXCEPTION 'plan member %: subscription, person and added_at never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.removed_at IS NOT NULL AND NEW.removed_at IS DISTINCT FROM OLD.removed_at THEN
                    RAISE EXCEPTION 'plan member %: removed_at is set once and never changes (a re-add is a new row)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.removed_at IS NULL AND NEW.removed_at IS NOT NULL THEN
                    -- Serialise with a usage that checks "is an active member" under the same row (see header).
                    UPDATE plan_subscriptions SET updated_at = updated_at WHERE id = OLD.subscription_id;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER plan_members_guard BEFORE INSERT OR UPDATE ON plan_members
                FOR EACH ROW EXECUTE FUNCTION plan_members_guard();

            CREATE OR REPLACE FUNCTION plan_members_cap_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_status text;
                v_max integer;
                v_active integer;
            BEGIN
                -- A no-op UPDATE, not only a lock: two members added at once serialise here; at READ COMMITTED the
                -- second counts with the first in view, at REPEATABLE READ it gets a serialization error.
                UPDATE plan_subscriptions s SET updated_at = s.updated_at WHERE s.id = NEW.subscription_id
                    RETURNING s.status, (SELECT p.max_members FROM plans p WHERE p.id = s.plan_id) INTO v_status, v_max;
                IF NOT FOUND THEN
                    RETURN NULL; -- the subscription FK reports it
                END IF;
                IF v_status <> 'active' THEN
                    RAISE EXCEPTION 'plan subscription % is %: no member can be added', NEW.subscription_id, v_status
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT count(*) INTO v_active FROM plan_members WHERE subscription_id = NEW.subscription_id AND removed_at IS NULL;
                IF v_active > v_max THEN
                    RAISE EXCEPTION 'plan subscription % would have % active members, more than the plan''s max_members %',
                        NEW.subscription_id, v_active, v_max USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER plan_members_cap_guard AFTER INSERT ON plan_members
                FOR EACH ROW EXECUTE FUNCTION plan_members_cap_guard();

            CREATE TABLE entitlement_usages (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                source_type text NOT NULL,
                source_id uuid NOT NULL,
                person_id uuid NOT NULL,
                benefit_key text NOT NULL,
                booking_id uuid NULL,
                service_order_id uuid NULL,
                used_at timestamptz(6) NOT NULL,
                reversed_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT entitlement_usages_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT entitlement_usages_booking_person_foreign FOREIGN KEY (booking_id, person_id)
                    REFERENCES bookings (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT entitlement_usages_service_order_person_foreign FOREIGN KEY (service_order_id, person_id)
                    REFERENCES service_orders (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT entitlement_usages_id_booking_unique UNIQUE (id, booking_id),
                CONSTRAINT entitlement_usages_source_type_check CHECK (source_type IN ('package','plan')),
                CONSTRAINT entitlement_usages_benefit_key_check CHECK (benefit_key ~ '^[a-z][a-z0-9_]*_count$'),
                CONSTRAINT entitlement_usages_target_check CHECK (num_nonnulls(booking_id, service_order_id) <= 1),
                CONSTRAINT entitlement_usages_reversed_check CHECK (reversed_at IS NULL OR reversed_at >= used_at)
            );
            -- Remaining count = snapshot count minus live usages (spec index).
            CREATE INDEX entitlement_usages_source_index ON entitlement_usages (source_type, source_id, benefit_key);
            CREATE INDEX entitlement_usages_person_id_index ON entitlement_usages (person_id);
            -- A retried booking or order cannot use a benefit twice (decision 10); they also serve the composite FKs
            -- with the full indexes below.
            CREATE UNIQUE INDEX entitlement_usages_one_live_per_booking_unique ON entitlement_usages (booking_id)
                WHERE reversed_at IS NULL;
            CREATE UNIQUE INDEX entitlement_usages_one_live_per_order_benefit_unique ON entitlement_usages (service_order_id, benefit_key)
                WHERE reversed_at IS NULL;
            CREATE INDEX entitlement_usages_booking_index ON entitlement_usages (booking_id, person_id) WHERE booking_id IS NOT NULL;
            CREATE INDEX entitlement_usages_service_order_index ON entitlement_usages (service_order_id, person_id)
                WHERE service_order_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION entitlement_usages_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.reversed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'an entitlement usage is created live (reversed_at NULL), not already reversed'
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.used_at > clock_timestamp() + interval '1 minute' THEN
                        RAISE EXCEPTION 'entitlement usage: used_at % lies in the future', NEW.used_at
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.source_type, NEW.source_id, NEW.person_id, NEW.benefit_key, NEW.booking_id, NEW.service_order_id, NEW.used_at)
                   IS DISTINCT FROM
                   (OLD.source_type, OLD.source_id, OLD.person_id, OLD.benefit_key, OLD.booking_id, OLD.service_order_id, OLD.used_at) THEN
                    RAISE EXCEPTION 'entitlement usage %: source, person, benefit, booking, order and used_at never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.reversed_at IS NOT NULL AND NEW.reversed_at IS DISTINCT FROM OLD.reversed_at THEN
                    RAISE EXCEPTION 'entitlement usage %: reversed_at is set once and never changes (a re-use is a new row)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER entitlement_usages_guard BEFORE INSERT OR UPDATE ON entitlement_usages
                FOR EACH ROW EXECUTE FUNCTION entitlement_usages_guard();

            CREATE OR REPLACE FUNCTION entitlement_usages_cap_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_person uuid;
                v_status text;
                v_starts date;
                v_ends date;
                v_snapshot jsonb;
                v_count integer;
                v_live integer;
            BEGIN
                -- A no-op UPDATE of the source, not only a lock (repo CLAUDE.md): two usages of one source serialise
                -- here; at READ COMMITTED the second counts with the first in view, at REPEATABLE READ it gets a
                -- serialization error. RETURNING reads the source as it is after any writer it waited for.
                IF NEW.source_type = 'package' THEN
                    UPDATE package_purchases SET updated_at = updated_at WHERE id = NEW.source_id
                        RETURNING person_id, status, starts_on, ends_on, benefits_snapshot
                        INTO v_person, v_status, v_starts, v_ends, v_snapshot;
                ELSE
                    UPDATE plan_subscriptions SET updated_at = updated_at WHERE id = NEW.source_id
                        RETURNING NULL::uuid, status, starts_on, ends_on, benefits_snapshot
                        INTO v_person, v_status, v_starts, v_ends, v_snapshot;
                END IF;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'entitlement usage: % % does not exist', NEW.source_type, NEW.source_id
                        USING ERRCODE = 'foreign_key_violation';
                END IF;
                IF v_status <> 'active' THEN
                    RAISE EXCEPTION 'entitlement usage: % % is %, not active', NEW.source_type, NEW.source_id, v_status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NOT (services_today() >= v_starts AND services_today() < v_ends) THEN
                    RAISE EXCEPTION 'entitlement usage: % % covers [%, %), not today %', NEW.source_type, NEW.source_id,
                        v_starts, v_ends, services_today() USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.source_type = 'package' AND v_person IS DISTINCT FROM NEW.person_id THEN
                    RAISE EXCEPTION 'entitlement usage: person % did not buy package purchase %', NEW.person_id, NEW.source_id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.source_type = 'plan' AND NOT EXISTS (
                    SELECT 1 FROM plan_members WHERE subscription_id = NEW.source_id AND person_id = NEW.person_id AND removed_at IS NULL) THEN
                    RAISE EXCEPTION 'entitlement usage: person % is not an active member of plan subscription %', NEW.person_id, NEW.source_id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- R3: the key must exist and hold a positive whole number (the snapshot CHECK bounds it to integer).
                IF jsonb_typeof(v_snapshot -> NEW.benefit_key) IS DISTINCT FROM 'number' THEN
                    RAISE EXCEPTION 'entitlement usage: benefit % is not in the snapshot of % %', NEW.benefit_key, NEW.source_type, NEW.source_id
                        USING ERRCODE = 'check_violation';
                END IF;
                v_count := (v_snapshot ->> NEW.benefit_key)::integer;
                SELECT count(*) INTO v_live FROM entitlement_usages
                    WHERE source_type = NEW.source_type AND source_id = NEW.source_id AND benefit_key = NEW.benefit_key
                      AND reversed_at IS NULL;
                IF v_live > v_count THEN
                    RAISE EXCEPTION 'entitlement usage: % % would use benefit % % times, more than the % bought',
                        NEW.source_type, NEW.source_id, NEW.benefit_key, v_live, v_count USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER entitlement_usages_cap_guard AFTER INSERT ON entitlement_usages
                FOR EACH ROW EXECUTE FUNCTION entitlement_usages_cap_guard();

            CREATE TABLE insurance_claims (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                person_id uuid NOT NULL,
                insurer_partner_id uuid NOT NULL,
                booking_id uuid NULL,
                service_order_id uuid NULL,
                claimed_taka bigint NOT NULL,
                approved_taka bigint NULL,
                status text NOT NULL,
                document_file_ids uuid[] NOT NULL DEFAULT '{}',
                submitted_at timestamptz(6) NULL,
                decided_at timestamptz(6) NULL,
                decision_note text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT insurance_claims_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT insurance_claims_insurer_partner_id_foreign FOREIGN KEY (insurer_partner_id)
                    REFERENCES partners (id) ON DELETE RESTRICT,
                CONSTRAINT insurance_claims_booking_person_foreign FOREIGN KEY (booking_id, person_id)
                    REFERENCES bookings (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT insurance_claims_service_order_person_foreign FOREIGN KEY (service_order_id, person_id)
                    REFERENCES service_orders (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT insurance_claims_claimed_taka_check CHECK (claimed_taka > 0),
                CONSTRAINT insurance_claims_approved_taka_check CHECK (approved_taka >= 0),
                CONSTRAINT insurance_claims_approved_within_check CHECK (approved_taka IS NULL OR approved_taka <= claimed_taka),
                CONSTRAINT insurance_claims_status_check CHECK (status IN
                    ('draft','submitted','approved','partly_approved','rejected','paid')),
                CONSTRAINT insurance_claims_approved_amount_check CHECK (
                    status NOT IN ('approved','partly_approved','paid') OR approved_taka IS NOT NULL),
                CONSTRAINT insurance_claims_submitted_check CHECK (status = 'draft' OR submitted_at IS NOT NULL),
                CONSTRAINT insurance_claims_decided_check CHECK (
                    status NOT IN ('approved','partly_approved','rejected','paid') OR decided_at IS NOT NULL),
                CONSTRAINT insurance_claims_document_file_ids_check CHECK (array_position(document_file_ids, NULL) IS NULL)
            );
            -- Q: my claims (also serves the person_id foreign key).
            CREATE INDEX insurance_claims_person_index ON insurance_claims (person_id, created_at DESC);
            CREATE INDEX insurance_claims_insurer_partner_id_index ON insurance_claims (insurer_partner_id, status);
            CREATE INDEX insurance_claims_booking_index ON insurance_claims (booking_id, person_id) WHERE booking_id IS NOT NULL;
            CREATE INDEX insurance_claims_service_order_index ON insurance_claims (service_order_id, person_id)
                WHERE service_order_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION insurance_claims_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IN ('submitted','approved','partly_approved','rejected','paid') THEN
                        RAISE EXCEPTION 'an insurance claim is created draft, not %', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                ELSE
                    IF (NEW.person_id, NEW.insurer_partner_id) IS DISTINCT FROM (OLD.person_id, OLD.insurer_partner_id) THEN
                        RAISE EXCEPTION 'insurance claim %: person and insurer never change', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'draft' AND NEW.status = 'submitted')
                        OR (OLD.status = 'submitted' AND NEW.status IN ('approved','partly_approved','rejected'))
                        OR (OLD.status IN ('approved','partly_approved') AND NEW.status = 'paid')) THEN
                        RAISE EXCEPTION 'insurance claim % may not move from % to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.status <> 'draft'
                       AND (NEW.claimed_taka, NEW.booking_id, NEW.service_order_id) IS DISTINCT FROM (OLD.claimed_taka, OLD.booking_id, OLD.service_order_id) THEN
                        RAISE EXCEPTION 'insurance claim % is %: the claimed amount, booking and order are frozen', OLD.id, OLD.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.status IN ('approved','partly_approved','rejected','paid')
                       AND (NEW.approved_taka, NEW.decided_at) IS DISTINCT FROM (OLD.approved_taka, OLD.decided_at) THEN
                        RAISE EXCEPTION 'insurance claim % is %: the approved amount and decision time are frozen', OLD.id, OLD.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                -- R13: the insurer is a partner of kind 'insurer' (partners.kind is immutable: no lock needed).
                IF EXISTS (SELECT 1 FROM partners WHERE id = NEW.insurer_partner_id AND kind <> 'insurer') THEN
                    RAISE EXCEPTION 'insurance claim: partner % is not an insurer', NEW.insurer_partner_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER insurance_claims_guard BEFORE INSERT OR UPDATE ON insurance_claims
                FOR EACH ROW EXECUTE FUNCTION insurance_claims_guard();

            -- R2: money-like M13 rows are never deleted or truncated (finance retention gets its own path later).
            CREATE OR REPLACE FUNCTION services_refuse_delete() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '%: % refused (the row is kept; it moves by status, removed_at or reversed_at)', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            SQL);

        foreach (['package_purchases', 'plan_subscriptions', 'plan_members', 'entitlement_usages', 'insurance_claims'] as $table) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION services_refuse_delete();
                CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table}
                    FOR EACH STATEMENT EXECUTE FUNCTION services_refuse_delete();
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS insurance_claims;
            DROP TABLE IF EXISTS entitlement_usages;
            DROP TABLE IF EXISTS plan_members;
            DROP TABLE IF EXISTS plan_subscriptions;
            DROP TABLE IF EXISTS corporate_accounts;
            DROP TABLE IF EXISTS plans;
            DROP TABLE IF EXISTS package_purchases;
            DROP TABLE IF EXISTS packages;
            DROP FUNCTION IF EXISTS services_refuse_delete();
            DROP FUNCTION IF EXISTS insurance_claims_guard();
            DROP FUNCTION IF EXISTS entitlement_usages_cap_guard();
            DROP FUNCTION IF EXISTS entitlement_usages_guard();
            DROP FUNCTION IF EXISTS plan_members_cap_guard();
            DROP FUNCTION IF EXISTS plan_members_guard();
            DROP FUNCTION IF EXISTS plan_subscriptions_guard();
            DROP FUNCTION IF EXISTS package_purchases_guard();
            DROP FUNCTION IF EXISTS services_today();
            DROP FUNCTION IF EXISTS services_benefits_valid(jsonb);
            SQL);
    }
};
