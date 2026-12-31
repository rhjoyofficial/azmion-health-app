<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * What a consult and an invited friend earn (plan-WP-14 decisions 6 and 7, "The rules that the database holds"). The database asks for the
 * reason itself, so no program makes tokens out of nothing:
 *
 * - Tokens of a consult need its counted row in `perk_credits` with the same number, also when a part of the money went back. The row is
 *   asked once, in the transaction that makes the tokens. It is deleted years before the tokens' own rows, and the book stays right without it.
 * - An invite counts with a basket of the friend that is final since before this month and of which enough money is still here today; at most
 *   so many for one inviter and one for a phone. Who was passed over stays so, and two people never invite each other.
 *
 * The body of perks_assert_lot_cause (2026_12_30_014005) stands there in full; only the two sentences below change, and back again.
 */
return new class extends Migration
{
    private const string PAID_BASKET = <<<'SQL'
                SELECT status, payer_user_id INTO r FROM checkouts WHERE id = l.source_checkout_id;
                IF r.status IS DISTINCT FROM 'paid' OR r.payer_user_id IS DISTINCT FROM l.user_id THEN
                    RAISE EXCEPTION 'lot %: tokens are earned on a paid checkout of the payer; checkout % is %', p_lot, l.source_checkout_id, r.status
                        USING ERRCODE = 'check_violation';
                END IF;
        SQL;

    private const string COUNTED_CREDIT = <<<'SQL'
                SELECT state, tokens, user_id INTO r FROM perk_credits WHERE checkout_id = l.source_checkout_id;
                IF NOT FOUND OR r.state <> 'counted' OR r.tokens <> l.amount OR r.user_id <> l.user_id THEN
                    RAISE EXCEPTION 'lot %: checkout % has no counted credit of % tokens for this user', p_lot, l.source_checkout_id, l.amount
                        USING ERRCODE = 'check_violation';
                END IF;
        SQL;

    private const string TWO_PEOPLE = <<<'SQL'
                IF l.user_id <> r.invitee_user_id AND l.user_id <> r.inviter_user_id THEN
        SQL;

    private const string AT_MOST_THE_REWARD = <<<'SQL'
                IF l.amount > perks_setting(CASE WHEN l.user_id = r.inviter_user_id THEN 'invite.reward_tokens' ELSE 'invite.reward_tokens_new_user' END) THEN
                    RAISE EXCEPTION 'lot %: % tokens are more than the invite reward', p_lot, l.amount USING ERRCODE = 'check_violation';
                END IF;
        SQL;

    public function up(): void
    {
        self::cause([self::PAID_BASKET => self::COUNTED_CREDIT, self::TWO_PEOPLE => self::AT_MOST_THE_REWARD."\n".self::TWO_PEOPLE]);
        DB::unprepared(<<<'SQL'
            -- The basket and not its row in perk_credits: that row goes years before this one.
            ALTER TABLE invite_redemptions ADD COLUMN asked_month date NULL, ADD COLUMN passed_over_at timestamptz(6) NULL, ADD COLUMN qualified_checkout_id uuid NULL,
                ADD CONSTRAINT invite_redemptions_qualified_checkout_id_foreign FOREIGN KEY (qualified_checkout_id) REFERENCES checkouts (id) ON DELETE RESTRICT,
                ADD CONSTRAINT invite_redemptions_qualified_checkout_id_unique UNIQUE (qualified_checkout_id),
                ADD CONSTRAINT invite_redemptions_qualified_pair_check CHECK ((qualified_at IS NULL) = (qualified_checkout_id IS NULL)),
                ADD CONSTRAINT invite_redemptions_passed_over_check CHECK (passed_over_at IS NULL OR qualified_at IS NULL);
            -- Q: friends for whom nobody was paid yet and who may still count.
            CREATE INDEX invite_redemptions_open_index ON invite_redemptions (invite_code_id) WHERE qualified_at IS NULL AND passed_over_at IS NULL;
            -- Q: did this phone bring a reward in the window.
            CREATE INDEX invite_redemptions_device_index ON invite_redemptions (device_fingerprint_hash, qualified_at) WHERE device_fingerprint_hash IS NOT NULL;
            -- Q: consults of the last weeks that somebody has decided about, for those without a credit.
            CREATE INDEX consults_final_index ON consults (ended_at) WHERE ended_at IS NOT NULL AND service_outcome IS NOT NULL;

            CREATE OR REPLACE FUNCTION invite_redemptions_kept_money() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_kept bigint;
                v_reward bigint;
                n bigint;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- Both codes are written, by id: two people who take each other's code at the same moment wait here.
                    PERFORM 1 FROM invite_codes WHERE id = NEW.invite_code_id OR user_id = NEW.invitee_user_id ORDER BY id FOR UPDATE;
                    UPDATE invite_codes SET updated_at = updated_at WHERE id = NEW.invite_code_id OR user_id = NEW.invitee_user_id;
                    IF EXISTS (SELECT 1 FROM invite_codes theirs JOIN invite_redemptions r ON r.invitee_user_id = theirs.user_id
                               JOIN invite_codes mine ON mine.id = r.invite_code_id
                               WHERE theirs.id = NEW.invite_code_id AND mine.user_id = NEW.invitee_user_id) THEN
                        RAISE EXCEPTION 'invite: two people do not invite each other' USING ERRCODE = 'check_violation';
                    END IF;
                ELSIF OLD.qualified_checkout_id IS NOT NULL AND NEW.qualified_checkout_id IS DISTINCT FROM OLD.qualified_checkout_id THEN
                    RAISE EXCEPTION 'invite %: the basket that counted never changes', OLD.id USING ERRCODE = 'check_violation';
                ELSIF OLD.passed_over_at IS NOT NULL AND (NEW.passed_over_at IS DISTINCT FROM OLD.passed_over_at OR NEW.qualified_checkout_id IS NOT NULL) THEN
                    RAISE EXCEPTION 'invite %: it was passed over and stays so', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.qualified_checkout_id IS NULL OR (TG_OP = 'UPDATE' AND OLD.qualified_checkout_id IS NOT NULL) THEN
                    RETURN NEW;
                END IF;

                v_reward := perks_setting('invite.reward_tokens') + perks_setting('invite.reward_tokens_new_user');
                -- Final before this month began (Dhaka), so that no reward tells the day of a consult.
                IF NOT EXISTS (SELECT 1 FROM perk_credits WHERE checkout_id = NEW.qualified_checkout_id AND user_id = NEW.invitee_user_id AND state = 'counted'
                               AND base_taka > 0 AND base_taka * perks_setting('tokens.per_taka') >= v_reward
                               AND counted_at < date_trunc('month', now(), 'Asia/Dhaka')) THEN
                    RAISE EXCEPTION 'invite %: basket % is not a counted one of the invited person with enough money, final before this month', NEW.id, NEW.qualified_checkout_id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- Weeks may lie between the counting and this day: what is here now? The basket comes before the code, as in every writer.
                UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.qualified_checkout_id
                    RETURNING greatest(0, money_paid_taka - dues_added_taka - refunded_taka) INTO v_kept;
                IF v_kept = 0 OR v_kept * perks_setting('tokens.per_taka') < v_reward THEN
                    RAISE EXCEPTION 'invite %: only % taka of basket % are kept today', NEW.id, v_kept, NEW.qualified_checkout_id USING ERRCODE = 'check_violation';
                END IF;
                UPDATE invite_codes SET updated_at = updated_at WHERE id = NEW.invite_code_id;
                SELECT count(*) INTO n FROM invite_redemptions WHERE invite_code_id = NEW.invite_code_id AND id <> NEW.id
                    AND qualified_at > now() - perks_setting('invite.reward_window_days') * interval '1 day';
                IF n >= perks_setting('invite.max_rewards') THEN
                    RAISE EXCEPTION 'invite %: the inviter has % rewards in this time already', NEW.id, n USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.device_fingerprint_hash IS NOT NULL THEN
                    -- The two friends may have two inviters: the rows of the same phone are the ones that both must write.
                    UPDATE invite_redemptions SET updated_at = updated_at WHERE device_fingerprint_hash = NEW.device_fingerprint_hash AND id <> NEW.id;
                    IF EXISTS (SELECT 1 FROM invite_redemptions WHERE device_fingerprint_hash = NEW.device_fingerprint_hash AND id <> NEW.id
                               AND qualified_at > now() - perks_setting('fraud.rewards_per_device_days') * interval '1 day') THEN
                        RAISE EXCEPTION 'invite %: this phone has brought a reward already', NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER invite_redemptions_kept_money BEFORE INSERT OR UPDATE ON invite_redemptions
                FOR EACH ROW EXECUTE FUNCTION invite_redemptions_kept_money();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                n bigint;
                m bigint;
            BEGIN
                SELECT count(*) FILTER (WHERE qualified_checkout_id IS NOT NULL), count(*) FILTER (WHERE passed_over_at IS NOT NULL) INTO n, m FROM invite_redemptions;
                IF n + m > 0 THEN
                    RAISE EXCEPTION 'cannot go back: % invites that counted, % that were passed over', n, m USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;
            DROP TRIGGER invite_redemptions_kept_money ON invite_redemptions;
            DROP FUNCTION invite_redemptions_kept_money();
            DROP INDEX consults_final_index, invite_redemptions_device_index, invite_redemptions_open_index;
            ALTER TABLE invite_redemptions DROP COLUMN qualified_checkout_id, DROP COLUMN passed_over_at, DROP COLUMN asked_month;
            SQL);
        self::cause([self::COUNTED_CREDIT => self::PAID_BASKET, self::AT_MOST_THE_REWARD."\n" => '']);
    }

    /** @param array<string, string> $sentences old => new, each found exactly once */
    private static function cause(array $sentences): void
    {
        $body = (string) DB::scalar("SELECT pg_get_functiondef('perks_assert_lot_cause(uuid)'::regprocedure)");
        foreach ($sentences as $old => $new) {
            if (substr_count($body, $old) !== 1) {
                throw new RuntimeException('perks_assert_lot_cause does not hold the sentence that this migration changes');
            }
            $body = str_replace($old, $new, $body);
        }
        DB::connection()->getPdo()->exec($body);
    }
};
