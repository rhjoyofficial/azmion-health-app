<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M14 Bionic perks, part 1 (spec/02 section 15; FR-BNC-01 to 06, FR-PAY-12; plan-WP-05 decisions 5, 7, 9, 15 and
 * review items R2, R4, R19): bionic_customers, bionic_links, perk_tiers, customer_types, coupons,
 * coupon_redemptions, invite_codes, invite_redemptions. Raw SQL: the safety lives in CHECKs and triggers.
 * The token book and loyalty tables are migration 001710.
 *
 * - checkouts gets UNIQUE (id, payer_user_id): the target of the composite FKs coupon_redemptions (checkout_id,
 *   user_id) and token_lots (source_checkout_id, user_id) (decision 5): the redeemer / earner is the checkout's payer.
 * - perk_tiers, coupons: applies_to is a non-empty subset of the checkout purpose types (R4), with no NULL element.
 * - bionic_customers: perk_tier_key and customer_type_key are FKs to the key columns (the spec draws both relations;
 *   an import naming an unknown tier is refused, not stored). phone_hash is a 32-byte blind index.
 * - bionic_links: one live link per user and per shop customer (spec); bionic_links_guard: the consent is a given
 *   'bionic_link' consent of the linking user's own person (decision 5); who, which customer, which consent and the
 *   link time never change; unlinked_at is set once.
 * - coupons: the NULL-safe kind/value CHECK (decision 7, spec hole: the spec's CHECK passes a percent coupon with
 *   value_bp NULL), use limits > 0, money >= 0.
 * - coupon_redemptions (decision 7, R2, R4, R19):
 *   - coupon_redemptions_guard, on INSERT: makes a no-op UPDATE of the coupon row (CLAUDE.md: a lock-only guard
 *     fails at REPEATABLE READ) and of the checkout row (serialises with a change of the checkout's subtotal or
 *     discount), then refuses: a reversed-at-birth row; redeemed_at later than the clock; an inactive coupon; now()
 *     (transaction time, R19) outside [valid_from, valid_to); live uses passing max_uses or the user's passing
 *     max_uses_per_user; a checkout that is not open or awaiting payment; and the R4 caps (perks_assert_coupon_caps);
 *   - on UPDATE: coupon, user, checkout, discount, redeemed_at and device are frozen; reversed_at is set once and
 *     never cleared (a re-use is a new row, which passes the INSERT caps), and only while the checkout is cancelled
 *     or expired (verifier round 2 LOW B; a no-op UPDATE of the checkout serialises it with a settle);
 *   - checkouts_reversed_coupon_guard: a checkout with a reversed redemption never becomes paid or free;
 *   - DELETE and TRUNCATE refused;
 *   - coupon_redemptions_sum_check (deferred, at COMMIT): the redemptions of a checkout (reversed ones too: the
 *     discount was given on that checkout) sum to checkouts.coupon_discount_taka, and every redemption still fits the
 *     R4 caps. Fires on redemption INSERT and on checkouts INSERT (discount > 0) and UPDATE of coupon_discount_taka,
 *     subtotal_taka or purpose_type (R4: every write path).
 *   - R4 caps, integer arithmetic: discount <= value_taka (fixed) or <= round half up(value_bp x subtotal / 10000)
 *     (percent); <= max_discount_taka when set; subtotal >= min_spend_taka; purpose_type in applies_to.
 * - invite_codes: code is 6 to 16 capital letters and digits (decision 9, ASSUMPTION); the owner never changes.
 * - invite_redemptions (decision 9, R2): the invitee is not the code owner; code and invitee frozen; qualified_at
 *   and reward_entry_id set once; reward_entry_id needs qualified_at and must be the invite_reward entry of the
 *   token book whose source is this row ('invite_redemption', id); DELETE and TRUNCATE refused.
 * - The device rule (RT-49) stays in the Action (WP-14).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE checkouts ADD CONSTRAINT checkouts_id_payer_unique UNIQUE (id, payer_user_id);

            -- Shared by the money-like tables of M14 (R2): a row that holds tokens, a discount or a reward is never
            -- removed; finance retention gets its own path later (like refunds in WP-04).
            CREATE OR REPLACE FUNCTION perks_refuse_delete() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'table %: % refused (a perks record that holds tokens, a discount or a reward is never removed)', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

            CREATE TABLE perk_tiers (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL,
                name_en text NOT NULL,
                name_bn text NOT NULL,
                discount_bp integer NOT NULL,
                max_discount_taka bigint NULL,
                applies_to text[] NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT perk_tiers_key_unique UNIQUE (key),
                CONSTRAINT perk_tiers_discount_bp_check CHECK (discount_bp BETWEEN 0 AND 10000),
                CONSTRAINT perk_tiers_max_discount_taka_check CHECK (max_discount_taka IS NULL OR max_discount_taka >= 0),
                CONSTRAINT perk_tiers_applies_to_check CHECK (cardinality(applies_to) > 0
                    AND array_position(applies_to, NULL) IS NULL
                    AND applies_to <@ ARRAY['booking','doctor_chat','package','plan','service_order','wallet_topup','fee_difference']::text[])
            );

            CREATE TABLE customer_types (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL,
                name_en text NOT NULL,
                name_bn text NOT NULL,
                token_earn_bp integer NOT NULL,
                is_default boolean NOT NULL DEFAULT false,
                rules jsonb NOT NULL DEFAULT '{}',
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT customer_types_key_unique UNIQUE (key),
                CONSTRAINT customer_types_token_earn_bp_check CHECK (token_earn_bp BETWEEN 0 AND 10000)
            );
            -- One default type (spec).
            CREATE UNIQUE INDEX customer_types_one_default_unique ON customer_types (is_default) WHERE is_default;

            CREATE TABLE bionic_customers (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                shop_customer_ref text NOT NULL,
                phone_hash bytea NOT NULL,
                perk_tier_key text NOT NULL,
                customer_type_key text NOT NULL,
                is_sample boolean NOT NULL DEFAULT false,
                imported_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT bionic_customers_perk_tier_key_foreign FOREIGN KEY (perk_tier_key) REFERENCES perk_tiers (key) ON DELETE RESTRICT,
                CONSTRAINT bionic_customers_customer_type_key_foreign FOREIGN KEY (customer_type_key) REFERENCES customer_types (key) ON DELETE RESTRICT,
                CONSTRAINT bionic_customers_shop_customer_ref_unique UNIQUE (shop_customer_ref),
                CONSTRAINT bionic_customers_phone_hash_check CHECK (octet_length(phone_hash) = 32)
            );
            -- Q: link by phone.
            CREATE INDEX bionic_customers_phone_hash_index ON bionic_customers (phone_hash);
            CREATE INDEX bionic_customers_perk_tier_key_index ON bionic_customers (perk_tier_key);
            CREATE INDEX bionic_customers_customer_type_key_index ON bionic_customers (customer_type_key);

            CREATE TABLE bionic_links (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL,
                bionic_customer_id uuid NOT NULL,
                consent_record_id uuid NOT NULL,
                linked_at timestamptz(6) NOT NULL,
                unlinked_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT bionic_links_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT bionic_links_bionic_customer_id_foreign FOREIGN KEY (bionic_customer_id) REFERENCES bionic_customers (id) ON DELETE RESTRICT,
                CONSTRAINT bionic_links_consent_record_id_foreign FOREIGN KEY (consent_record_id) REFERENCES consent_records (id) ON DELETE RESTRICT,
                CONSTRAINT bionic_links_unlinked_at_check CHECK (unlinked_at IS NULL OR unlinked_at >= linked_at)
            );
            CREATE UNIQUE INDEX bionic_links_one_live_per_user_unique ON bionic_links (user_id) WHERE unlinked_at IS NULL;
            CREATE UNIQUE INDEX bionic_links_one_live_per_customer_unique ON bionic_links (bionic_customer_id) WHERE unlinked_at IS NULL;
            -- Full indexes for the RESTRICT checks (the partial UNIQUEs cover live links only).
            CREATE INDEX bionic_links_user_id_index ON bionic_links (user_id);
            CREATE INDEX bionic_links_bionic_customer_id_index ON bionic_links (bionic_customer_id);
            CREATE INDEX bionic_links_consent_record_id_index ON bionic_links (consent_record_id);

            CREATE OR REPLACE FUNCTION bionic_links_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.user_id, NEW.bionic_customer_id, NEW.consent_record_id, NEW.linked_at)
                       IS DISTINCT FROM (OLD.user_id, OLD.bionic_customer_id, OLD.consent_record_id, OLD.linked_at) THEN
                        RAISE EXCEPTION 'bionic link %: user, shop customer, consent and link time never change', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.unlinked_at IS NOT NULL AND NEW.unlinked_at IS DISTINCT FROM OLD.unlinked_at THEN
                        RAISE EXCEPTION 'bionic link % is unlinked: unlinked_at is set once (a new link is a new row)', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                -- The consent must be the linking user's own (FR-BNC-01): a given consent, recorded for a bionic link,
                -- of the person whose login links. A missing consent row is left to the FK.
                IF EXISTS (SELECT 1 FROM consent_records WHERE id = NEW.consent_record_id) AND NOT EXISTS (
                    SELECT 1 FROM consent_records r JOIN persons p ON p.id = r.person_id
                     WHERE r.id = NEW.consent_record_id AND p.user_id = NEW.user_id
                       AND r.action = 'given' AND r.context = 'bionic_link') THEN
                    RAISE EXCEPTION 'bionic link: consent % is not a given bionic_link consent of the linking user''s own person', NEW.consent_record_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER bionic_links_guard BEFORE INSERT OR UPDATE ON bionic_links
                FOR EACH ROW EXECUTE FUNCTION bionic_links_guard();

            CREATE TABLE coupons (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                code citext NOT NULL,
                kind text NOT NULL,
                value_bp integer NULL,
                value_taka bigint NULL,
                max_discount_taka bigint NULL,
                min_spend_taka bigint NOT NULL DEFAULT 0,
                applies_to text[] NOT NULL,
                valid_from timestamptz(6) NOT NULL,
                valid_to timestamptz(6) NOT NULL,
                max_uses integer NULL,
                max_uses_per_user integer NOT NULL DEFAULT 1,
                is_active boolean NOT NULL DEFAULT true,
                created_by uuid NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT coupons_created_by_foreign FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT coupons_code_unique UNIQUE (code),
                CONSTRAINT coupons_code_check CHECK (char_length(btrim(code::text)) > 0),
                CONSTRAINT coupons_kind_check CHECK (kind IN ('percent','fixed')),
                -- Decision 7: NULL-safe (the spec's form passes a percent coupon whose value_bp is NULL).
                CONSTRAINT coupons_value_check CHECK (
                    (kind = 'percent' AND value_bp IS NOT NULL AND value_bp BETWEEN 1 AND 10000 AND value_taka IS NULL)
                    OR (kind = 'fixed' AND value_taka IS NOT NULL AND value_taka > 0 AND value_bp IS NULL)),
                CONSTRAINT coupons_max_discount_taka_check CHECK (max_discount_taka IS NULL OR max_discount_taka >= 0),
                CONSTRAINT coupons_min_spend_taka_check CHECK (min_spend_taka >= 0),
                CONSTRAINT coupons_applies_to_check CHECK (cardinality(applies_to) > 0
                    AND array_position(applies_to, NULL) IS NULL
                    AND applies_to <@ ARRAY['booking','doctor_chat','package','plan','service_order','wallet_topup','fee_difference']::text[]),
                CONSTRAINT coupons_valid_range_check CHECK (valid_to > valid_from),
                CONSTRAINT coupons_max_uses_check CHECK (max_uses IS NULL OR max_uses > 0),
                CONSTRAINT coupons_max_uses_per_user_check CHECK (max_uses_per_user > 0)
            );
            CREATE INDEX coupons_created_by_index ON coupons (created_by);

            CREATE TABLE coupon_redemptions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                coupon_id uuid NOT NULL,
                user_id uuid NOT NULL,
                checkout_id uuid NOT NULL,
                discount_taka bigint NOT NULL,
                redeemed_at timestamptz(6) NOT NULL,
                reversed_at timestamptz(6) NULL,
                device_fingerprint_hash bytea NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT coupon_redemptions_coupon_id_foreign FOREIGN KEY (coupon_id) REFERENCES coupons (id) ON DELETE RESTRICT,
                CONSTRAINT coupon_redemptions_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                -- Decision 5: the redeeming user is the checkout's payer.
                CONSTRAINT coupon_redemptions_checkout_payer_foreign FOREIGN KEY (checkout_id, user_id)
                    REFERENCES checkouts (id, payer_user_id) ON DELETE RESTRICT,
                CONSTRAINT coupon_redemptions_coupon_checkout_unique UNIQUE (coupon_id, checkout_id),
                CONSTRAINT coupon_redemptions_discount_taka_check CHECK (discount_taka > 0),
                CONSTRAINT coupon_redemptions_reversed_at_check CHECK (reversed_at IS NULL OR reversed_at >= redeemed_at),
                CONSTRAINT coupon_redemptions_device_fingerprint_hash_check CHECK (
                    device_fingerprint_hash IS NULL OR octet_length(device_fingerprint_hash) = 32)
            );
            -- Q: per-user use limit, fraud scan.
            CREATE INDEX coupon_redemptions_coupon_user_index ON coupon_redemptions (coupon_id, user_id);
            CREATE INDEX coupon_redemptions_user_id_index ON coupon_redemptions (user_id);
            -- Serves the composite checkout FK and the discount sum per checkout.
            CREATE INDEX coupon_redemptions_checkout_index ON coupon_redemptions (checkout_id, user_id);

            -- R4: one redemption against its coupon and its checkout as they stand now.
            CREATE OR REPLACE FUNCTION perks_assert_coupon_caps(p_redemption uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                r record;
                v_cap bigint;
            BEGIN
                SELECT cr.id, cr.discount_taka, c.code, c.kind, c.value_bp, c.value_taka, c.max_discount_taka,
                       c.min_spend_taka, c.applies_to, k.id AS checkout_id, k.subtotal_taka, k.purpose_type
                  INTO r
                  FROM coupon_redemptions cr
                  JOIN coupons c ON c.id = cr.coupon_id
                  JOIN checkouts k ON k.id = cr.checkout_id
                 WHERE cr.id = p_redemption;
                IF NOT FOUND THEN
                    RETURN;
                END IF;
                IF NOT (r.purpose_type = ANY (r.applies_to)) THEN
                    RAISE EXCEPTION 'coupon %: does not apply to a % checkout (applies to %)', r.code, r.purpose_type, r.applies_to
                        USING ERRCODE = 'check_violation';
                END IF;
                IF r.subtotal_taka < r.min_spend_taka THEN
                    RAISE EXCEPTION 'coupon %: checkout % subtotal % taka is below the minimum spend % taka', r.code, r.checkout_id, r.subtotal_taka, r.min_spend_taka
                        USING ERRCODE = 'check_violation';
                END IF;
                -- Round half up in whole taka, integer arithmetic (FR-PAY-08): (bp x subtotal + 5000) / 10000.
                v_cap := CASE WHEN r.kind = 'fixed' THEN r.value_taka ELSE (r.value_bp::bigint * r.subtotal_taka + 5000) / 10000 END;
                IF r.discount_taka > v_cap THEN
                    RAISE EXCEPTION 'coupon %: discount % taka is above the coupon value % taka', r.code, r.discount_taka, v_cap
                        USING ERRCODE = 'check_violation';
                END IF;
                IF r.max_discount_taka IS NOT NULL AND r.discount_taka > r.max_discount_taka THEN
                    RAISE EXCEPTION 'coupon %: discount % taka is above its maximum discount % taka', r.code, r.discount_taka, r.max_discount_taka
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION coupon_redemptions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                c record;
                v_status text;
                v_live bigint;
                v_live_user bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.coupon_id, NEW.user_id, NEW.checkout_id, NEW.discount_taka, NEW.redeemed_at, NEW.device_fingerprint_hash)
                       IS DISTINCT FROM (OLD.coupon_id, OLD.user_id, OLD.checkout_id, OLD.discount_taka, OLD.redeemed_at, OLD.device_fingerprint_hash) THEN
                        RAISE EXCEPTION 'coupon redemption %: coupon, user, checkout, discount, time and device never change', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.reversed_at IS NOT NULL AND NEW.reversed_at IS DISTINCT FROM OLD.reversed_at THEN
                        RAISE EXCEPTION 'coupon redemption % is reversed: reversed_at is set once (a re-use is a new redemption)', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- Verifier round 2 LOW B: a reversal frees the coupon's place, so it is tied to the checkout: only
                    -- once the checkout is cancelled or expired (it never paid with this discount). The no-op UPDATE
                    -- serialises with a concurrent settle of the checkout (checkouts_reversed_coupon_guard refuses the
                    -- settle that comes second). A paid checkout gives its coupon back only through its refund
                    -- (carried to WP-14).
                    IF OLD.reversed_at IS NULL AND NEW.reversed_at IS NOT NULL THEN
                        UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING status INTO v_status;
                        IF FOUND AND v_status NOT IN ('cancelled','expired') THEN
                            RAISE EXCEPTION 'coupon redemption % is reversed only once its checkout is cancelled or expired (it is %)', OLD.id, v_status
                                USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                    RETURN NEW;
                END IF;

                IF NEW.reversed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a coupon redemption is created live: reversed_at is set later'
                        USING ERRCODE = 'check_violation';
                END IF;
                -- R19: the app supplies redeemed_at; it may not lie in the future (clock time: an Action reads its clock
                -- after its transaction began, so now() would refuse every honest row).
                IF NEW.redeemed_at > clock_timestamp() THEN
                    RAISE EXCEPTION 'coupon redemption: redeemed_at % is in the future', NEW.redeemed_at
                        USING ERRCODE = 'check_violation';
                END IF;
                -- A no-op UPDATE, not only a lock: a second redemption of this coupon waits for this transaction, and at
                -- REPEATABLE READ the later one gets a serialization error (repo CLAUDE.md).
                UPDATE coupons SET updated_at = updated_at WHERE id = NEW.coupon_id
                    RETURNING code, is_active, valid_from, valid_to, max_uses, max_uses_per_user INTO c;
                IF NOT FOUND THEN
                    RETURN NEW; -- the coupon FK reports it
                END IF;
                IF NOT c.is_active THEN
                    RAISE EXCEPTION 'coupon % is not active', c.code USING ERRCODE = 'check_violation';
                END IF;
                -- R19: the validity window is checked against the transaction time, not the supplied value.
                IF now() < c.valid_from OR now() >= c.valid_to THEN
                    RAISE EXCEPTION 'coupon % is not valid now (valid from % to %)', c.code, c.valid_from, c.valid_to
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT count(*), count(*) FILTER (WHERE user_id = NEW.user_id) INTO v_live, v_live_user
                  FROM coupon_redemptions WHERE coupon_id = NEW.coupon_id AND reversed_at IS NULL;
                IF c.max_uses IS NOT NULL AND v_live + 1 > c.max_uses THEN
                    RAISE EXCEPTION 'coupon % is used up: % live use(s) of at most %', c.code, v_live, c.max_uses
                        USING ERRCODE = 'check_violation';
                END IF;
                IF v_live_user + 1 > c.max_uses_per_user THEN
                    RAISE EXCEPTION 'coupon %: user % already has % live use(s) of at most % per user', c.code, NEW.user_id, v_live_user, c.max_uses_per_user
                        USING ERRCODE = 'check_violation';
                END IF;
                -- The checkout row too: a change of its subtotal, purpose or discount waits for this redemption.
                UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING status INTO v_status;
                IF FOUND AND v_status NOT IN ('open','awaiting_payment') THEN
                    RAISE EXCEPTION 'coupon %: checkout % is %, a coupon is redeemed only on an open checkout', c.code, NEW.checkout_id, v_status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER coupon_redemptions_guard BEFORE INSERT OR UPDATE ON coupon_redemptions
                FOR EACH ROW EXECUTE FUNCTION coupon_redemptions_guard();

            -- Verifier round 2 LOW B: a checkout that gave its coupon use back never settles with that discount.
            CREATE OR REPLACE FUNCTION checkouts_reversed_coupon_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM coupon_redemptions WHERE checkout_id = NEW.id AND reversed_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'checkout % gave back its coupon use (a reversed coupon redemption): it never becomes %', NEW.id, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER checkouts_reversed_coupon_guard BEFORE UPDATE OF status ON checkouts
                FOR EACH ROW WHEN (NEW.status IN ('paid','free') AND OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION checkouts_reversed_coupon_guard();

            -- R4 caps on INSERT, once the row exists (the checks read it back with its coupon and checkout).
            CREATE OR REPLACE FUNCTION coupon_redemptions_caps() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM perks_assert_coupon_caps(NEW.id);
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER coupon_redemptions_caps AFTER INSERT ON coupon_redemptions
                FOR EACH ROW EXECUTE FUNCTION coupon_redemptions_caps();

            CREATE TRIGGER coupon_redemptions_no_delete BEFORE DELETE ON coupon_redemptions
                FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete();
            CREATE TRIGGER coupon_redemptions_no_truncate BEFORE TRUNCATE ON coupon_redemptions
                FOR EACH STATEMENT EXECUTE FUNCTION perks_refuse_delete();

            -- Decision 7 + R4, at COMMIT: the coupon discount of a checkout is exactly what its redemptions gave, and each
            -- redemption still fits its coupon against the checkout as it is now.
            CREATE OR REPLACE FUNCTION perks_assert_coupon_sum(p_checkout uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                v_discount bigint;
                v_sum bigint;
                v_redemption uuid;
            BEGIN
                SELECT coupon_discount_taka INTO v_discount FROM checkouts WHERE id = p_checkout;
                IF NOT FOUND THEN
                    RETURN;
                END IF;
                SELECT coalesce(sum(discount_taka), 0) INTO v_sum FROM coupon_redemptions WHERE checkout_id = p_checkout;
                IF v_sum <> v_discount THEN
                    RAISE EXCEPTION 'checkout % has a coupon discount of % taka but its coupon redemptions sum to % taka', p_checkout, v_discount, v_sum
                        USING ERRCODE = 'check_violation';
                END IF;
                FOR v_redemption IN SELECT id FROM coupon_redemptions WHERE checkout_id = p_checkout LOOP
                    PERFORM perks_assert_coupon_caps(v_redemption);
                END LOOP;
            END;
            $$;

            CREATE OR REPLACE FUNCTION coupon_redemptions_sum_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM perks_assert_coupon_sum(NEW.checkout_id);
                RETURN NULL;
            END;
            $$;
            CREATE OR REPLACE FUNCTION checkouts_coupon_sum_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM perks_assert_coupon_sum(NEW.id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER coupon_redemptions_sum_check AFTER INSERT ON coupon_redemptions
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION coupon_redemptions_sum_check();
            CREATE CONSTRAINT TRIGGER checkouts_coupon_sum_check_insert AFTER INSERT ON checkouts
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (NEW.coupon_discount_taka <> 0)
                EXECUTE FUNCTION checkouts_coupon_sum_check();
            CREATE CONSTRAINT TRIGGER checkouts_coupon_sum_check AFTER UPDATE OF coupon_discount_taka, subtotal_taka, purpose_type ON checkouts
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (OLD.coupon_discount_taka IS DISTINCT FROM NEW.coupon_discount_taka
                      OR OLD.subtotal_taka IS DISTINCT FROM NEW.subtotal_taka
                      OR OLD.purpose_type IS DISTINCT FROM NEW.purpose_type)
                EXECUTE FUNCTION checkouts_coupon_sum_check();

            CREATE TABLE invite_codes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL,
                code text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT invite_codes_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT invite_codes_user_id_unique UNIQUE (user_id),
                CONSTRAINT invite_codes_code_unique UNIQUE (code),
                -- Decision 9 (ASSUMPTION): reads well on a phone.
                CONSTRAINT invite_codes_code_check CHECK (code ~ '^[A-Z0-9]{6,16}$')
            );

            CREATE OR REPLACE FUNCTION invite_codes_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.user_id IS DISTINCT FROM OLD.user_id THEN
                    RAISE EXCEPTION 'invite code %: its owner never changes (the inviter of every redemption)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER invite_codes_guard BEFORE UPDATE ON invite_codes
                FOR EACH ROW EXECUTE FUNCTION invite_codes_guard();

            CREATE TABLE invite_redemptions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                invite_code_id uuid NOT NULL,
                invitee_user_id uuid NOT NULL,
                qualified_at timestamptz(6) NULL,
                reward_entry_id uuid NULL,
                device_fingerprint_hash bytea NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT invite_redemptions_invite_code_id_foreign FOREIGN KEY (invite_code_id) REFERENCES invite_codes (id) ON DELETE RESTRICT,
                CONSTRAINT invite_redemptions_invitee_user_id_foreign FOREIGN KEY (invitee_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT invite_redemptions_reward_entry_id_foreign FOREIGN KEY (reward_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT invite_redemptions_invitee_user_id_unique UNIQUE (invitee_user_id),
                CONSTRAINT invite_redemptions_reward_entry_id_unique UNIQUE (reward_entry_id),
                -- Decision 9: a reward comes only after the first paid purchase (RT-16).
                CONSTRAINT invite_redemptions_reward_check CHECK (reward_entry_id IS NULL OR qualified_at IS NOT NULL),
                CONSTRAINT invite_redemptions_device_fingerprint_hash_check CHECK (
                    device_fingerprint_hash IS NULL OR octet_length(device_fingerprint_hash) = 32)
            );
            CREATE INDEX invite_redemptions_invite_code_id_index ON invite_redemptions (invite_code_id);

            CREATE OR REPLACE FUNCTION invite_redemptions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                e record;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF EXISTS (SELECT 1 FROM invite_codes WHERE id = NEW.invite_code_id AND user_id = NEW.invitee_user_id) THEN
                        RAISE EXCEPTION 'invite redemption: user % cannot use their own invite code', NEW.invitee_user_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                ELSE
                    IF (NEW.invite_code_id, NEW.invitee_user_id) IS DISTINCT FROM (OLD.invite_code_id, OLD.invitee_user_id) THEN
                        RAISE EXCEPTION 'invite redemption %: code and invitee never change', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.qualified_at IS NOT NULL AND NEW.qualified_at IS DISTINCT FROM OLD.qualified_at THEN
                        RAISE EXCEPTION 'invite redemption %: qualified_at is set once', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.reward_entry_id IS NOT NULL AND NEW.reward_entry_id IS DISTINCT FROM OLD.reward_entry_id THEN
                        RAISE EXCEPTION 'invite redemption %: reward_entry_id is set once', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                -- The reward is the token-book invite_reward entry posted for THIS redemption (R1 ties its lots back here).
                IF NEW.reward_entry_id IS NOT NULL AND (TG_OP = 'INSERT' OR OLD.reward_entry_id IS NULL) THEN
                    SELECT book, kind, source_type, source_id INTO e FROM journal_entries WHERE id = NEW.reward_entry_id;
                    IF FOUND AND (e.book <> 'reward_tokens' OR e.kind <> 'invite_reward'
                                  OR e.source_type <> 'invite_redemption' OR e.source_id <> NEW.id) THEN
                        RAISE EXCEPTION 'invite redemption %: reward entry % is not the token-book invite_reward entry of this redemption', NEW.id, NEW.reward_entry_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER invite_redemptions_guard BEFORE INSERT OR UPDATE ON invite_redemptions
                FOR EACH ROW EXECUTE FUNCTION invite_redemptions_guard();
            CREATE TRIGGER invite_redemptions_no_delete BEFORE DELETE ON invite_redemptions
                FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete();
            CREATE TRIGGER invite_redemptions_no_truncate BEFORE TRUNCATE ON invite_redemptions
                FOR EACH STATEMENT EXECUTE FUNCTION perks_refuse_delete();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS invite_redemptions;
            DROP TABLE IF EXISTS invite_codes;
            DROP TRIGGER IF EXISTS checkouts_reversed_coupon_guard ON checkouts;
            DROP TRIGGER IF EXISTS checkouts_coupon_sum_check ON checkouts;
            DROP TRIGGER IF EXISTS checkouts_coupon_sum_check_insert ON checkouts;
            DROP TABLE IF EXISTS coupon_redemptions;
            DROP TABLE IF EXISTS coupons;
            DROP TABLE IF EXISTS bionic_links;
            DROP TABLE IF EXISTS bionic_customers;
            DROP TABLE IF EXISTS customer_types;
            DROP TABLE IF EXISTS perk_tiers;
            ALTER TABLE checkouts DROP CONSTRAINT IF EXISTS checkouts_id_payer_unique;
            DROP FUNCTION IF EXISTS invite_redemptions_guard();
            DROP FUNCTION IF EXISTS invite_codes_guard();
            DROP FUNCTION IF EXISTS checkouts_coupon_sum_check();
            DROP FUNCTION IF EXISTS coupon_redemptions_sum_check();
            DROP FUNCTION IF EXISTS perks_assert_coupon_sum(uuid);
            DROP FUNCTION IF EXISTS coupon_redemptions_caps();
            DROP FUNCTION IF EXISTS checkouts_reversed_coupon_guard();
            DROP FUNCTION IF EXISTS coupon_redemptions_guard();
            DROP FUNCTION IF EXISTS perks_assert_coupon_caps(uuid);
            DROP FUNCTION IF EXISTS bionic_links_guard();
            DROP FUNCTION IF EXISTS perks_refuse_delete();
            SQL);
    }
};
