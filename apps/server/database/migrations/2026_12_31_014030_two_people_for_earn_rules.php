<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A rule for earning tokens is money that we give away (plan-WP-14 decision 9, WP-14c): it goes on, gets in front of other rules or lasts longer
 * only when a second person has agreed to exactly that in the same transaction. Off, and shorter, one person does alone. What it gives never
 * changes at all (token_earn_rules_guard, 001710). Rules that were on before stay on.
 */
return new class extends Migration
{
    private const string OLD_KINDS = "'due_waiver','wallet_adjustment','wallet_payout','held_payment','bank_panel','item_failed','left_share','last_payout','left_account','payout_hold_lift','setting_value','coupon_cost','step_terms','partner_share'";

    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->kinds(self::OLD_KINDS.",'earn_rule'");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION token_earn_rules_second_person() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_ask boolean := NEW.is_active AND coalesce(NEW.valid_to > now(), true);
            BEGIN
                IF v_ask AND TG_OP = 'UPDATE' THEN
                    v_ask := NOT (OLD.is_active AND coalesce(OLD.valid_to > now(), true))
                        OR NEW.priority <> OLD.priority
                        OR coalesce(NEW.valid_to, 'infinity') > coalesce(OLD.valid_to, 'infinity');
                END IF;
                -- decided_at is the time of the transaction that decided (money_approvals_guard), so an old agreement opens nothing.
                IF v_ask AND NOT EXISTS (SELECT 1 FROM money_approvals WHERE kind = 'earn_rule' AND subject_id = NEW.id AND status = 'approved'
                    AND decided_at = now() AND payload = jsonb_build_object('priority', NEW.priority, 'until', floor(extract(epoch FROM NEW.valid_to))::bigint)) THEN
                    RAISE EXCEPTION 'token earn rule %: a second person must agree to it', NEW.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER token_earn_rules_second_person BEFORE INSERT OR UPDATE ON token_earn_rules
                FOR EACH ROW EXECUTE FUNCTION token_earn_rules_second_person();

            -- Q: the rules of the office, newest first.
            CREATE INDEX token_earn_rules_newest_index ON token_earn_rules (created_at DESC, id DESC);
            -- Q: where the tokens of the last days came from.
            CREATE INDEX token_lots_created_index ON token_lots (created_at) INCLUDE (source, amount);
            -- Q: the invites of the last weeks, in numbers.
            CREATE INDEX invite_redemptions_created_index ON invite_redemptions (created_at) INCLUDE (invite_code_id, qualified_at, passed_over_at);
            SQL);
        RowVersion::guard('token_earn_rules');
    }

    /** Requests about a rule stay as evidence: the way back is closed once there is one. */
    public function down(): void
    {
        $asked = DB::table('money_approvals')->where('kind', 'earn_rule')->count();
        if ($asked > 0) {
            throw new RuntimeException("cannot go back: {$asked} requests about a rule for earning tokens");
        }
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        RowVersion::unguard('token_earn_rules');
        DB::unprepared(<<<'SQL'
            DROP INDEX invite_redemptions_created_index, token_lots_created_index, token_earn_rules_newest_index;
            DROP TRIGGER token_earn_rules_second_person ON token_earn_rules;
            DROP FUNCTION token_earn_rules_second_person();
            SQL);
        $this->kinds(self::OLD_KINDS);
    }

    private function kinds(string $kinds): void
    {
        DB::connection()->getPdo()->exec("ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_kind_check, ADD CONSTRAINT money_approvals_kind_check CHECK (kind IN ({$kinds}))");
    }
};
