<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A second person for what makes the nightly deletion take more (plan-WP-25 decision 9): a shorter time in a retention setting, a higher
 * number in its brake. The body of 022000 with one more question in front (App\Core\Settings\Checks\KeepsLess asks the same in the app).
 * The system actor is let through: only the console writes as it, never a request.
 */
return new class extends Migration
{
    private const string KEYS = "'money.two_person_threshold_taka','services.commission_bp','tokens.per_taka','tokens.max_earn_bp','invite.reward_tokens','invite.reward_tokens_new_user'";

    public function up(): void
    {
        $system = SystemActor::ID;
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION setting_change_keeps_less(change setting_changes) RETURNS boolean
            LANGUAGE plpgsql STABLE AS \$\$
            DECLARE
                least numeric;
                most numeric;
            BEGIN
                IF change.key NOT LIKE 'retention.%' OR change.action <> 'set' OR change.changed_by = '{$system}'
                   OR jsonb_typeof(change.new_value) <> 'number' THEN
                    RETURN false;
                END IF;
                WITH live AS (
                    SELECT c.new_value, c.effective_from, c.version FROM setting_changes c
                    WHERE c.key = change.key AND c.scope_type = change.scope_type AND c.action = 'set'
                      AND NOT EXISTS (SELECT 1 FROM setting_changes x WHERE x.cancels_change_id = c.id)
                ), standing AS (
                    SELECT new_value FROM live WHERE effective_from > change.changed_at
                    UNION ALL
                    SELECT coalesce(
                        (SELECT new_value FROM live WHERE effective_from <= change.changed_at ORDER BY effective_from DESC, version DESC LIMIT 1),
                        (SELECT d.default_value FROM setting_definitions d WHERE d.key = change.key))
                )
                SELECT min(new_value::text::numeric), max(new_value::text::numeric) INTO least, most FROM standing WHERE jsonb_typeof(new_value) = 'number';

                RETURN coalesce(CASE WHEN change.key LIKE 'retention.brake\_%' THEN change.new_value::text::numeric > least
                    ELSE change.new_value::text::numeric < most END, false);
            END;
            \$\$;
            SQL);
        $this->guard('NEW.key <> ALL (ARRAY['.self::KEYS.']) AND NOT setting_change_keeps_less(NEW)');
    }

    public function down(): void
    {
        $this->guard('NEW.key <> ALL (ARRAY['.self::KEYS.'])');
        DB::unprepared('DROP FUNCTION setting_change_keeps_less(setting_changes)');
    }

    /** @param  literal-string  $free  what one person may change alone */
    private function guard(string $free): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION setting_changes_second_person() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$free} THEN
                    RETURN NEW;
                END IF;
                IF NEW.effective_from > NEW.changed_at THEN
                    RAISE EXCEPTION 'setting % needs a second person and counts at once, never from a later day', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                -- decided_at is the time of the transaction that decided (money_approvals_guard), so an old agreement opens nothing.
                IF NOT EXISTS (SELECT 1 FROM money_approvals a WHERE a.kind = 'setting_value' AND a.status = 'approved'
                    AND a.payload ->> 'key' = NEW.key AND a.payload -> 'value' = coalesce(NEW.new_value, 'null'::jsonb)
                    AND a.decided_by = NEW.changed_by AND a.decided_at = now()) THEN
                    RAISE EXCEPTION 'setting % needs the agreement of a second person in the same transaction', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }
};
