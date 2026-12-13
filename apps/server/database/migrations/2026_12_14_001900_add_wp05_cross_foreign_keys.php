<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The foreign keys that join the WP-05 groups to each other, and the WP-03 / WP-04 columns that waited for a WP-05
 * table (plan-WP-05 decisions 3, 5 and 8, review item R20; the four area columns were joined in 001200). Each group
 * built its side with these columns as plain indexed uuids; every column here already has an index that leads with it,
 * and every composite target UNIQUE was built by the group that owns the target (patient_dues' is added here).
 *
 * - RESTRICT everywhere (health, money and partner records are never removed while something points at them), except
 *   voice_notes.summary_draft_id SET NULL (spec/02, a summary is a convenience) and the two R20 back FKs.
 * - R20: rows that point at each other are written in order (the intervention, then its due, then the intervention's
 *   patient_due_id; the usage, then bookings.entitlement_usage_id). The back FKs are DEFERRABLE INITIALLY DEFERRED
 *   with NO ACTION: no referential action, checked at COMMIT.
 * - consult_notes.ai_draft_id and prescription_versions.ai_draft_id are RESTRICT, not spec/02's SET NULL (decision 3:
 *   a signed note or version refuses every UPDATE, so a SET NULL would only make the draft undeletable with a confusing
 *   error).
 * - prescription_shares_partner_kind_guard (decision 3): a prescription is shared only with a pharmacy. partners.kind
 *   never changes (R13), so the read needs no lock.
 * - Loyalty (decision 8): CHECK checkouts_loyalty_tier_check (a loyalty discount names its tier) and
 *   checkouts_loyalty_tier_guard (the tier applies to the checkout's purpose; the discount is not above its cap nor above
 *   discount_bp of the subtotal, half up; a tier is taken only while active and inside [valid_from, valid_to)).
 *   Tier terms never change after insert (R13), so the read needs no lock; a tier switched off in the same instant as
 *   a checkout takes it may still price that one checkout (the switch is not a money term).
 * - down() refuses first while users the starter users table cannot hold are left (verifier round 1 LOW 2).
 */
return new class extends Migration
{
    /** @var list<array{string, string, string}> table, constraint name, definition */
    private const array FOREIGN_KEYS = [
        // WP-03 / WP-04 columns that waited for WP-05 tables (decision 3)
        ['bookings', 'bookings_entitlement_usage_foreign', 'FOREIGN KEY (entitlement_usage_id, id) REFERENCES entitlement_usages (id, booking_id) DEFERRABLE INITIALLY DEFERRED'],
        ['voice_notes', 'voice_notes_summary_draft_id_foreign', 'FOREIGN KEY (summary_draft_id) REFERENCES ai_drafts (id) ON DELETE SET NULL'],
        ['prescription_versions', 'prescription_versions_ai_draft_id_foreign', 'FOREIGN KEY (ai_draft_id) REFERENCES ai_drafts (id) ON DELETE RESTRICT'],
        ['prescription_shares', 'prescription_shares_partner_id_foreign', 'FOREIGN KEY (partner_id) REFERENCES partners (id) ON DELETE RESTRICT'],
        ['prescription_shares', 'prescription_shares_service_order_foreign', 'FOREIGN KEY (service_order_id, partner_id) REFERENCES service_orders (id, partner_id) ON DELETE RESTRICT'],
        ['vault_items', 'vault_items_service_order_foreign', 'FOREIGN KEY (service_order_id, person_id) REFERENCES service_orders (id, person_id) ON DELETE RESTRICT'],
        ['hospitals', 'hospitals_partner_id_foreign', 'FOREIGN KEY (partner_id) REFERENCES partners (id) ON DELETE RESTRICT'],
        ['critical_alerts', 'critical_alerts_doctor_chat_id_foreign', 'FOREIGN KEY (doctor_chat_id) REFERENCES doctor_chats (id) ON DELETE RESTRICT'],
        ['checkouts', 'checkouts_loyalty_tier_id_foreign', 'FOREIGN KEY (loyalty_tier_id) REFERENCES loyalty_tiers (id) ON DELETE RESTRICT'],
        ['patient_dues', 'patient_dues_booking_intervention_foreign', 'FOREIGN KEY (booking_intervention_id, booking_id) REFERENCES booking_interventions (id, booking_id) ON DELETE RESTRICT'],
        ['booking_interventions', 'booking_interventions_patient_due_foreign', 'FOREIGN KEY (patient_due_id, id) REFERENCES patient_dues (id, booking_intervention_id) DEFERRABLE INITIALLY DEFERRED'],
        // Between WP-05 groups (decision 5)
        ['consult_notes', 'consult_notes_ai_draft_foreign', 'FOREIGN KEY (ai_draft_id, consult_id) REFERENCES ai_drafts (id, consult_id) ON DELETE RESTRICT'],
        ['doctor_chats', 'doctor_chats_ai_chat_session_id_foreign', 'FOREIGN KEY (ai_chat_session_id) REFERENCES ai_chat_sessions (id) ON DELETE RESTRICT'],
        ['ai_chat_messages', 'ai_chat_messages_doctor_chat_foreign', 'FOREIGN KEY (doctor_chat_id, session_id) REFERENCES doctor_chats (id, ai_chat_session_id) ON DELETE RESTRICT'],
        ['token_earn_rules', 'token_earn_rules_partner_service_id_foreign', 'FOREIGN KEY (partner_service_id) REFERENCES partner_services (id) ON DELETE RESTRICT'],
    ];

    public function up(): void
    {
        // Target of booking_interventions (patient_due_id, id); the due's own UNIQUE (booking_intervention_id) stays.
        DB::statement('ALTER TABLE patient_dues ADD CONSTRAINT patient_dues_id_booking_intervention_unique UNIQUE (id, booking_intervention_id)');

        foreach (self::FOREIGN_KEYS as [$table, $name, $definition]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} {$definition}");
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prescription_shares_partner_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_kind text;
            BEGIN
                SELECT kind INTO v_kind FROM partners WHERE id = NEW.partner_id;
                IF NOT FOUND THEN
                    RETURN NEW; -- the partner FK reports it
                END IF;
                IF v_kind <> 'pharmacy' THEN
                    RAISE EXCEPTION 'prescription share: partner % is a %, not a pharmacy', NEW.partner_id, v_kind
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER prescription_shares_partner_kind_guard BEFORE INSERT OR UPDATE OF partner_id ON prescription_shares
                FOR EACH ROW EXECUTE FUNCTION prescription_shares_partner_kind_guard();

            ALTER TABLE checkouts ADD CONSTRAINT checkouts_loyalty_tier_check
                CHECK (loyalty_discount_taka = 0 OR loyalty_tier_id IS NOT NULL);

            CREATE OR REPLACE FUNCTION checkouts_loyalty_tier_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                t record;
            BEGIN
                IF NEW.loyalty_tier_id IS NULL THEN
                    RETURN NEW;
                END IF;
                SELECT applies_to, max_discount_taka, discount_bp, is_active, valid_from, valid_to INTO t
                    FROM loyalty_tiers WHERE id = NEW.loyalty_tier_id;
                IF NOT FOUND THEN
                    RETURN NEW; -- the tier FK reports it
                END IF;
                IF NOT (NEW.purpose_type = ANY (t.applies_to)) THEN
                    RAISE EXCEPTION 'checkout %: loyalty tier % does not apply to %', NEW.id, NEW.loyalty_tier_id, NEW.purpose_type
                        USING ERRCODE = 'check_violation';
                END IF;
                IF t.max_discount_taka IS NOT NULL AND NEW.loyalty_discount_taka > t.max_discount_taka THEN
                    RAISE EXCEPTION 'checkout %: loyalty discount % taka is above the tier cap of % taka', NEW.id, NEW.loyalty_discount_taka, t.max_discount_taka
                        USING ERRCODE = 'check_violation';
                END IF;
                -- Verifier round 1 LOW 5: never above discount_bp of the subtotal, rounded half up in whole taka as
                -- coupons (R4): (bp x subtotal + 5000) / 10000.
                IF NEW.loyalty_discount_taka > (t.discount_bp::bigint * NEW.subtotal_taka + 5000) / 10000 THEN
                    RAISE EXCEPTION 'checkout %: loyalty discount % taka is above discount_bp % of the subtotal % taka (% taka)',
                        NEW.id, NEW.loyalty_discount_taka, t.discount_bp, NEW.subtotal_taka, (t.discount_bp::bigint * NEW.subtotal_taka + 5000) / 10000
                        USING ERRCODE = 'check_violation';
                END IF;
                -- The tier must be live when the checkout takes it (transaction time, R19); a checkout keeps the tier it
                -- was priced with when the tier is switched off later.
                IF TG_OP = 'INSERT' OR NEW.loyalty_tier_id IS DISTINCT FROM OLD.loyalty_tier_id THEN
                    IF NOT t.is_active THEN
                        RAISE EXCEPTION 'checkout %: loyalty tier % is not active', NEW.id, NEW.loyalty_tier_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF now() < t.valid_from OR (t.valid_to IS NOT NULL AND now() >= t.valid_to) THEN
                        RAISE EXCEPTION 'checkout %: loyalty tier % is not valid now (valid from % to %)', NEW.id, NEW.loyalty_tier_id, t.valid_from, t.valid_to
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER checkouts_loyalty_tier_guard
                BEFORE INSERT OR UPDATE OF loyalty_tier_id, loyalty_discount_taka, purpose_type, subtotal_taka ON checkouts
                FOR EACH ROW EXECUTE FUNCTION checkouts_loyalty_tier_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- Verifier round 1 LOW 2: 2026_12_12_000100 down puts users back in the starter shape (name, password and
            -- email NOT NULL) and fails half way while users without them are left (sample people, PIN-only users).
            -- Refuse here, first, before any WP-05 object is dropped.
            DO $$
            DECLARE
                n bigint;
            BEGIN
                -- The system actor (no password) is removed by its own migration, 2026_12_12_000105, before 000100 runs.
                SELECT count(*) INTO n FROM users
                    WHERE (name IS NULL OR password IS NULL OR email IS NULL) AND id <> '019b1000-0000-7000-8000-000000000001';
                IF n > 0 THEN
                    RAISE EXCEPTION 'migrate:reset: % users have no name, password or email, so 2026_12_12_000100 cannot put the users table back in its starter shape; on a local database run php artisan sample:reset first', n
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;
            DROP TRIGGER IF EXISTS checkouts_loyalty_tier_guard ON checkouts;
            DROP FUNCTION IF EXISTS checkouts_loyalty_tier_guard();
            ALTER TABLE checkouts DROP CONSTRAINT IF EXISTS checkouts_loyalty_tier_check;
            DROP TRIGGER IF EXISTS prescription_shares_partner_kind_guard ON prescription_shares;
            DROP FUNCTION IF EXISTS prescription_shares_partner_kind_guard();
            SQL);

        foreach (array_reverse(self::FOREIGN_KEYS) as [$table, $name]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
        }

        DB::statement('ALTER TABLE patient_dues DROP CONSTRAINT IF EXISTS patient_dues_id_booking_intervention_unique');
    }
};
