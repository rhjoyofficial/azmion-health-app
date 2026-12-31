<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * What makes the nightly deletion take more needs a second person (plan-WP-25 decision 9): a shorter time in a `retention.*` setting, a
 * higher number in its brake (App\Core\Settings\Checks\KeepsLess asks the same in the app). The system actor is let through there: only
 * the console writes as it, never a request. The rest of the function is the body of 022000.
 *
 * Whoever writes it: such a setting has one value for the whole house and is never planned for later, in neither direction. Then the value
 * in force is all there is to compare with. A plan that stands already stops this migration; it takes none away by itself.
 */
return new class extends Migration
{
    private const string KEYS = "'money.two_person_threshold_taka','services.commission_bp','tokens.per_taka','tokens.max_earn_bp','invite.reward_tokens','invite.reward_tokens_new_user'";

    public function up(): void
    {
        $planned = DB::table('setting_changes as c')->where('c.key', 'like', 'retention.%')->where('c.action', '<>', 'cancel')->whereRaw('c.effective_from > now()')
            ->whereNotExists(fn ($cancel) => $cancel->selectRaw('1')->from('setting_changes as x')->whereColumn('x.cancels_change_id', 'c.id'))->distinct()->orderBy('c.key')->pluck('c.key')->all();
        if ($planned !== []) {
            throw new RuntimeException('025005: a change is planned for later in '.implode(', ', $planned).'. A retention setting counts at once from now on: '
                .'cancel the plan on the page of the setting, then run the migration again.');
        }

        $system = SystemActor::ID;
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION setting_change_keeps_less(change setting_changes) RETURNS boolean
            LANGUAGE plpgsql STABLE AS \$\$
            DECLARE
                in_force jsonb;
            BEGIN
                IF change.key NOT LIKE 'retention.%' OR change.changed_by = '{$system}' OR jsonb_typeof(change.new_value) <> 'number' THEN
                    RETURN false;
                END IF;
                SELECT coalesce(
                    (SELECT c.new_value FROM setting_changes c WHERE c.key = change.key AND c.scope_type = 'global' AND c.action = 'set'
                        AND NOT EXISTS (SELECT 1 FROM setting_changes x WHERE x.cancels_change_id = c.id)
                        ORDER BY c.effective_from DESC, c.version DESC LIMIT 1),
                    (SELECT d.default_value FROM setting_definitions d WHERE d.key = change.key)) INTO in_force;
                IF in_force IS NULL OR jsonb_typeof(in_force) <> 'number' THEN
                    RETURN false;
                END IF;

                RETURN CASE WHEN change.key LIKE 'retention.brake\_%' THEN change.new_value::text::numeric > in_force::text::numeric
                    ELSE change.new_value::text::numeric < in_force::text::numeric END;
            END;
            \$\$;
            SQL);
        $this->guard(' AND NOT setting_change_keeps_less(NEW)', <<<'SQL'
                IF NEW.key LIKE 'retention.%' AND (NEW.action <> 'set' OR NEW.scope_type <> 'global') THEN
                    RAISE EXCEPTION 'setting % has one value for the whole house: it is set, never cleared or set for a part', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.key LIKE 'retention.%' AND NEW.effective_from > NEW.changed_at THEN
                    RAISE EXCEPTION 'setting % counts at once and is never planned for later', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
            SQL);
    }

    public function down(): void
    {
        $this->guard('', '');
        DB::unprepared('DROP FUNCTION setting_change_keeps_less(setting_changes)');
    }

    /**
     * @param  literal-string  $free  more of what one person may change alone
     * @param  literal-string  $first  what is refused before that is asked
     */
    private function guard(string $free, string $first): void
    {
        $keys = self::KEYS;
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION setting_changes_second_person() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                {$first}
                IF NEW.key <> ALL (ARRAY[{$keys}]){$free} THEN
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
