<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A way out for the tokens of sample people (plan-WP-14, moved from 14a). Finished sample consults earn tokens like all others, and the
 * guards of the token book would then stop every reset of the sample data.
 *
 * The door is the one of 2026_12_24_013016: only while `dorodi.sample_reset` is on (SampleRunner is its only writer), and only for rows and
 * balances of a sample login. The entries stay and are turned back by an entry of their own, so the book of a sample login ends at 0.
 * The check of the book waits for the COMMIT, where the door is shut again: MoneySample asks for it while the door stands open.
 */
return new class extends Migration
{
    private const string FIRST_QUESTION = 'SELECT id, kind, source_type, source_id INTO e FROM journal_entries WHERE id = NEW.entry_id;';

    private const string DOOR = <<<'SQL'
IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' AND EXISTS (SELECT 1 FROM users u WHERE u.id = a.owner_id AND u.is_sample) THEN
                    PERFORM perks_assert_token_totals(a.owner_id);
                    RETURN NULL;
                END IF;
                
SQL;

    public function up(): void
    {
        self::book(self::FIRST_QUESTION, self::DOOR.self::FIRST_QUESTION);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION perks_refuse_delete_but_sample_login() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM users u WHERE u.id = coalesce(to_jsonb(OLD) ->> 'user_id', to_jsonb(OLD) ->> 'invitee_user_id')::uuid AND u.is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'table %: % refused (a perks record that holds tokens, a discount or a reward is never removed)', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            SQL);
        self::deletes('perks_refuse_delete_but_sample_login', 'perks_refuse_delete_but_sample');
    }

    public function down(): void
    {
        self::deletes('perks_refuse_delete', 'perks_refuse_delete');
        DB::unprepared('DROP FUNCTION perks_refuse_delete_but_sample_login()');
        self::book(self::DOOR.self::FIRST_QUESTION, self::FIRST_QUESTION);
    }

    /**
     * @param  literal-string  $ofLogin
     * @param  literal-string  $ofBasket  tokens that were put aside belong to a basket
     */
    private static function deletes(string $ofLogin, string $ofBasket): void
    {
        foreach (['token_lots' => $ofLogin, 'loyalty_status' => $ofLogin, 'invite_redemptions' => $ofLogin, 'token_holds' => $ofBasket] as $table => $function) {
            DB::unprepared("DROP TRIGGER {$table}_no_delete ON {$table};
                CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$function}();");
        }
    }

    private static function book(string $old, string $new): void
    {
        $body = (string) DB::scalar("SELECT pg_get_functiondef('journal_lines_token_book_check()'::regprocedure)");
        if (substr_count($body, $old) !== 1) {
            throw new RuntimeException('journal_lines_token_book_check does not hold the sentence that this migration changes');
        }
        DB::connection()->getPdo()->exec(str_replace($old, $new, $body));
    }
};
