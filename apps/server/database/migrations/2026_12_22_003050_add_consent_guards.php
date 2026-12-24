<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decisions 25 and 27: consent texts as database rules.
 *
 * - One published version per key and language, and one published key under each sign-up tick (two publishes
 *   racing: one wins). The seeded rows are checked first; the migration stops with a list if they do not pass.
 * - consent_documents_version_guard: a new version keeps the audience, the sign-up tick and is_required of the latest
 *   earlier version of its key and may gain purposes but never lose one (the sign-up screen, ConsentStatus and
 *   AiListeningStatus rely on signup_required staying required, under tick 1, with ai_listening among its purposes).
 *   It reads every insert and every update of a draft; a published or retired text is frozen by the WP-03 trigger.
 * - Two consent contexts: `family` (a family membership accepted) and `dependant` (consents a family manager gives
 *   when adding a dependant). The ten contexts on main at a04e5b0 stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                doubles text;
            BEGIN
                SELECT string_agg(k, '; ' ORDER BY k) INTO doubles FROM (
                    SELECT 'key ' || key || ' ' || locale AS k FROM consent_documents WHERE status = 'published'
                    GROUP BY key, locale HAVING count(*) > 1
                    UNION ALL
                    SELECT 'tick ' || signup_tick || ' ' || locale FROM consent_documents
                    WHERE status = 'published' AND signup_tick IS NOT NULL
                    GROUP BY signup_tick, locale HAVING count(*) > 1) d;
                IF doubles IS NOT NULL THEN
                    RAISE EXCEPTION 'consent_documents has more than one published text for: % (retire the extra ones, then migrate again)', doubles;
                END IF;
            END;
            $$;
            CREATE UNIQUE INDEX consent_documents_published_key_unique ON consent_documents (key, locale)
                WHERE status = 'published';
            CREATE UNIQUE INDEX consent_documents_published_tick_unique ON consent_documents (signup_tick, locale)
                WHERE status = 'published' AND signup_tick IS NOT NULL;

            CREATE OR REPLACE FUNCTION consent_documents_version_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                earlier record;
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.status <> 'draft' THEN
                    RETURN NEW;
                END IF;
                SELECT d.audience, d.signup_tick, d.is_required, d.purposes, d.version INTO earlier
                FROM consent_documents d
                WHERE d.key = NEW.key AND d.version < NEW.version AND d.id <> NEW.id
                ORDER BY d.version DESC, (d.locale = NEW.locale) DESC
                LIMIT 1;
                IF NOT FOUND THEN
                    RETURN NEW;
                END IF;
                IF NEW.audience IS DISTINCT FROM earlier.audience
                   OR NEW.signup_tick IS DISTINCT FROM earlier.signup_tick
                   OR NEW.is_required IS DISTINCT FROM earlier.is_required THEN
                    RAISE EXCEPTION 'consent document % v% must keep the audience, sign-up tick and required flag of v% (consent_documents_version_guard)', NEW.key, NEW.version, earlier.version
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NOT (earlier.purposes <@ NEW.purposes) THEN
                    RAISE EXCEPTION 'consent document % v% may add purposes but never drop one of v% (consent_documents_version_guard)', NEW.key, NEW.version, earlier.version
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER consent_documents_version_guard BEFORE INSERT OR UPDATE ON consent_documents
                FOR EACH ROW EXECUTE FUNCTION consent_documents_version_guard();

            ALTER TABLE consent_records
                DROP CONSTRAINT consent_records_context_check,
                ADD CONSTRAINT consent_records_context_check CHECK (context IN ('signup','reconsent','consult','pharmacy_send',
                    'referral','bionic_link','caregiver_link','settings','doctor_onboarding','call_invite','family','dependant'));
            SQL);
    }

    public function down(): void
    {
        // consent_records is append-only; rows of the two contexts this migration added cannot meet the main a04e5b0
        // list, so they go, with their data (the append-only trigger is lifted for this one statement only).
        DB::unprepared(<<<'SQL'
            ALTER TABLE consent_records DISABLE TRIGGER consent_records_append_only;
            DELETE FROM consent_records WHERE context IN ('family','dependant');
            ALTER TABLE consent_records ENABLE TRIGGER consent_records_append_only;
            ALTER TABLE consent_records
                DROP CONSTRAINT consent_records_context_check,
                ADD CONSTRAINT consent_records_context_check CHECK (context IN ('signup','reconsent','consult','pharmacy_send',
                    'referral','bionic_link','caregiver_link','settings','doctor_onboarding','call_invite'));
            DROP TRIGGER IF EXISTS consent_documents_version_guard ON consent_documents;
            DROP FUNCTION IF EXISTS consent_documents_version_guard();
            DROP INDEX IF EXISTS consent_documents_published_tick_unique;
            DROP INDEX IF EXISTS consent_documents_published_key_unique;
            SQL);
    }
};
