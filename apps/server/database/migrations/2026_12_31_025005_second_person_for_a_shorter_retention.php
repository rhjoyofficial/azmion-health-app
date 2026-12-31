<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * What makes the nightly deletion take more needs a second person (plan-WP-25 decision 9): a shorter time in a `retention.*` setting, a
 * higher number in its brake (App\Core\Settings\Checks\KeepsLess asks the same in the app). The system actor is let through there: only
 * the console writes as it, never a request. It has a function and a trigger of its own:
 * setting_changes_second_person belongs to 013010, 014010 and 022000, and one of them that runs again would have put this rule away.
 *
 * Whoever writes it: such a setting has one value for the whole house and is never planned for later, in neither direction. Then the value
 * in force is all there is to compare with. A plan that stands already stops this migration; it takes none away by itself.
 */
return new class extends Migration
{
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
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION setting_changes_retention() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.action <> 'set' OR NEW.scope_type <> 'global' THEN
                    RAISE EXCEPTION 'setting % has one value for the whole house: it is set, never cleared or set for a part', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.effective_from > NEW.changed_at THEN
                    RAISE EXCEPTION 'setting % counts at once and is never planned for later', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                -- decided_at is the time of the transaction that decided (money_approvals_guard), so an old agreement opens nothing.
                IF setting_change_keeps_less(NEW) AND NOT EXISTS (SELECT 1 FROM money_approvals a WHERE a.kind = 'setting_value' AND a.status = 'approved'
                    AND a.payload ->> 'key' = NEW.key AND a.payload -> 'value' = NEW.new_value
                    AND a.decided_by = NEW.changed_by AND a.decided_at = now()) THEN
                    RAISE EXCEPTION 'setting % needs the agreement of a second person in the same transaction', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER setting_changes_retention BEFORE INSERT ON setting_changes
                FOR EACH ROW WHEN (NEW.key LIKE 'retention.%') EXECUTE FUNCTION setting_changes_retention();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER setting_changes_retention ON setting_changes;
            DROP FUNCTION setting_changes_retention();
            DROP FUNCTION setting_change_keeps_less(setting_changes);
            SQL);
    }
};
