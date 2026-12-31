<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-25 decision 7: a health record ends years after the last thing anybody did with it. A signed note, a signed prescription and the
 * messages with a doctor are never deleted, so their guards get one door. It opens only for a transaction that says so, only for a row
 * that is five years old, and never for somebody under a legal hold. The five years stand here and not in the setting: a wrong number or
 * a stolen login of an admin cannot take a younger one.
 *
 * A paper an order at a pharmacy was made from stays with the order; it is emptied, and `emptied_at` hides it from every page.
 */
return new class extends Migration
{
    private const string DOOR = <<<'SQL'
        CREATE OR REPLACE FUNCTION health_record_may_end(p_person uuid, p_last timestamptz) RETURNS boolean LANGUAGE sql STABLE AS $fn$
            SELECT coalesce(current_setting('dorodi.health_record_retention', true), '') = 'on'
                AND p_last < now() - interval '5 years'
                AND NOT EXISTS (SELECT 1 FROM legal_holds h WHERE h.released_at IS NULL
                    AND (h.person_id = p_person OR h.consult_id IN (SELECT c.id FROM consults c WHERE c.person_id = p_person)))
        $fn$
        SQL;

    /** Guard => [the words it stands before, what is let through]. */
    private const array DOORS = [
        'consult_notes_guard' => ['    IF OLD.closed_unsigned_at IS NOT NULL THEN', <<<'SQL'
                IF TG_OP = 'DELETE' AND health_record_may_end((SELECT c.person_id FROM consults c WHERE c.id = OLD.consult_id), greatest(OLD.created_at, OLD.signed_at, OLD.closed_unsigned_at)) THEN
                    RETURN OLD;
                END IF;

            SQL],
        'prescription_versions_guard' => ["    IF TG_OP = 'DELETE' THEN", <<<'SQL'
                IF TG_OP <> 'INSERT' AND health_record_may_end((SELECT p.person_id FROM prescriptions p WHERE p.id = OLD.prescription_id), greatest(OLD.created_at, OLD.signed_at, OLD.cancelled_at)) THEN
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    -- Emptied, whole: what the doctor wrote goes, who signed it and when stays.
                    IF OLD.emptied_at IS NULL AND NEW.emptied_at IS NOT NULL
                       AND num_nonnulls(NEW.diagnosis_code, NEW.chief_complaint_enc, NEW.findings_enc, NEW.advice_bn, NEW.advice_en,
                            NEW.pdf_file_id, NEW.check_number_enc) = 0
                       AND coalesce(NEW.amend_reason, '(erased text)') = '(erased text)' AND coalesce(NEW.cancel_reason, '(erased text)') = '(erased text)'
                       AND to_jsonb(NEW) - ARRAY['emptied_at','updated_at','diagnosis_enc','diagnosis_code','chief_complaint_enc','findings_enc','advice_bn','advice_en','amend_reason','cancel_reason',
                            'pdf_file_id','safety_facts_enc','check_number_enc','patient_words_enc','record_words_enc']
                         = to_jsonb(OLD) - ARRAY['emptied_at','updated_at','diagnosis_enc','diagnosis_code','chief_complaint_enc','findings_enc','advice_bn','advice_en','amend_reason','cancel_reason',
                            'pdf_file_id','safety_facts_enc','check_number_enc','patient_words_enc','record_words_enc'] THEN
                        RETURN NEW;
                    END IF;
                END IF;

            SQL],
        'prescription_children_guard' => ["    IF TG_OP IN ('UPDATE', 'DELETE') THEN", <<<'SQL'
                IF TG_OP <> 'INSERT' AND EXISTS (SELECT 1 FROM prescription_versions v JOIN prescriptions p ON p.id = v.prescription_id
                    WHERE v.id = OLD.version_id AND health_record_may_end(p.person_id, greatest(v.created_at, v.signed_at, v.cancelled_at))) THEN
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    -- Of a line that stays for an order: what the patient wrote or proved. What was signed stays as it was signed.
                    IF num_nonnulls(to_jsonb(NEW) ->> 'prior_evidence_vault_item_id', to_jsonb(NEW) ->> 'instructions_bn') = 0
                       AND to_jsonb(NEW) - ARRAY['prior_evidence_vault_item_id','prior_evidence_confirmed','instructions_bn','updated_at']
                         = to_jsonb(OLD) - ARRAY['prior_evidence_vault_item_id','prior_evidence_confirmed','instructions_bn','updated_at'] THEN
                        RETURN NEW;
                    END IF;
                END IF;

            SQL],
    ];

    /** The door 025000 gave the messages of a call becomes the one door of the whole record. */
    private const string CALL_DOOR = <<<'SQL'
        IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.call_messages_retention', true), '') = 'on'
               AND OLD.sent_at < now() - interval '5 years'
               AND NOT EXISTS (SELECT 1 FROM consults c JOIN legal_holds h ON h.released_at IS NULL
                    AND (h.person_id = c.person_id OR h.consult_id IN (SELECT o.id FROM consults o WHERE o.person_id = c.person_id)) WHERE c.id = OLD.consult_id) THEN
        SQL;

    private const string CALL_DOOR_NOW = <<<'SQL'
        IF TG_OP = 'DELETE' AND health_record_may_end((SELECT c.person_id FROM consults c WHERE c.id = OLD.consult_id), OLD.sent_at) THEN
        SQL;

    public function up(): void
    {
        DB::unprepared(self::DOOR);
        DB::unprepared('ALTER TABLE prescriptions ADD COLUMN emptied_at timestamptz;
            ALTER TABLE prescription_versions ADD COLUMN emptied_at timestamptz;
            ALTER TABLE consults ADD COLUMN words_gone_at timestamptz;');
        foreach (self::DOORS as $guard => [$before, $door]) {
            $this->change($guard, $before, $door.$before);
        }
        $this->change('call_messages_guard', self::CALL_DOOR, self::CALL_DOOR_NOW);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION doctor_chat_messages_guard() RETURNS trigger LANGUAGE plpgsql AS $fn$
            BEGIN
                IF TG_OP = 'DELETE' AND health_record_may_end((SELECT c.person_id FROM doctor_chats c WHERE c.id = OLD.chat_id), OLD.sent_at) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $fn$;
            DROP TRIGGER doctor_chat_messages_append_only ON doctor_chat_messages;
            CREATE TRIGGER doctor_chat_messages_append_only BEFORE DELETE OR UPDATE ON doctor_chat_messages FOR EACH ROW EXECUTE FUNCTION doctor_chat_messages_guard();

            -- A paper names the prescription it came from, and a prescription the paper that proved an older medicine: both go together.
            ALTER TABLE prescription_items DROP CONSTRAINT prescription_items_prior_evidence_vault_item_id_foreign,
                ADD CONSTRAINT prescription_items_prior_evidence_vault_item_id_foreign FOREIGN KEY (prior_evidence_vault_item_id) REFERENCES vault_items (id) DEFERRABLE INITIALLY IMMEDIATE;
            -- A prescription and its version of today name each other. It was to be asked at the commit; RESTRICT asks at once whatever it says.
            ALTER TABLE prescriptions DROP CONSTRAINT prescriptions_current_version_foreign,
                ADD CONSTRAINT prescriptions_current_version_foreign FOREIGN KEY (current_version_id, id) REFERENCES prescription_versions (id, prescription_id) DEFERRABLE INITIALLY DEFERRED;
            -- So do an alert and the visit that followed it.
            ALTER TABLE critical_alerts DROP CONSTRAINT critical_alerts_followup_booking_id_foreign,
                ADD CONSTRAINT critical_alerts_followup_booking_id_foreign FOREIGN KEY (followup_booking_id, id) REFERENCES bookings (id, critical_alert_id) DEFERRABLE INITIALLY IMMEDIATE;
            -- The visit after an alert stays for its money when the alert is gone; as long as it is to come it has one.
            ALTER TABLE bookings DROP CONSTRAINT bookings_alert_followup_check,
                ADD CONSTRAINT bookings_alert_followup_check CHECK (kind <> 'alert_followup' OR critical_alert_id IS NOT NULL
                    OR status NOT IN ('pending_payment','confirmed','in_queue','assigned','in_call'));

            -- Files whose record is gone and whose content still has to go: the job that takes them finds them here until it could.
            ALTER TABLE files ADD COLUMN ended_person_id uuid REFERENCES persons (id) ON DELETE RESTRICT;
            CREATE INDEX files_ended_index ON files (ended_person_id, id) WHERE ended_person_id IS NOT NULL AND deleted_at IS NULL;
            -- Nobody younger than the years can have a record that is over: the first question of every night.
            CREATE INDEX persons_created_index ON persons (created_at);
            -- A signed paper that is gone is asked for in the log, every night (SealCheck).
            CREATE INDEX deletion_logs_paper_index ON deletion_logs (record_id) WHERE data_type = 'prescription_versions';
            SQL);
    }

    /** Stops while an emptied paper is there: without its mark it would be shown as one that nobody can read. */
    public function down(): void
    {
        if (DB::table('prescriptions')->whereNotNull('emptied_at')->exists() || DB::table('files')->whereNotNull('ended_person_id')->whereNull('deleted_at')->exists()
            || DB::table('bookings')->where('kind', 'alert_followup')->whereNull('critical_alert_id')->exists()) {
            throw new RuntimeException('025041: health records have ended since, and what stays of them does not fit the rules before this migration.');
        }
        DB::unprepared(<<<'SQL'
            DROP INDEX deletion_logs_paper_index;
            DROP INDEX persons_created_index;
            ALTER TABLE files DROP COLUMN ended_person_id;
            ALTER TABLE bookings DROP CONSTRAINT bookings_alert_followup_check,
                ADD CONSTRAINT bookings_alert_followup_check CHECK (kind <> 'alert_followup' OR critical_alert_id IS NOT NULL);
            ALTER TABLE prescription_items DROP CONSTRAINT prescription_items_prior_evidence_vault_item_id_foreign,
                ADD CONSTRAINT prescription_items_prior_evidence_vault_item_id_foreign FOREIGN KEY (prior_evidence_vault_item_id) REFERENCES vault_items (id) ON DELETE RESTRICT;
            ALTER TABLE prescriptions DROP CONSTRAINT prescriptions_current_version_foreign,
                ADD CONSTRAINT prescriptions_current_version_foreign FOREIGN KEY (current_version_id, id) REFERENCES prescription_versions (id, prescription_id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED;
            ALTER TABLE critical_alerts DROP CONSTRAINT critical_alerts_followup_booking_id_foreign,
                ADD CONSTRAINT critical_alerts_followup_booking_id_foreign FOREIGN KEY (followup_booking_id, id) REFERENCES bookings (id, critical_alert_id) ON DELETE RESTRICT;
            DROP TRIGGER doctor_chat_messages_append_only ON doctor_chat_messages;
            CREATE TRIGGER doctor_chat_messages_append_only BEFORE DELETE OR UPDATE ON doctor_chat_messages FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION doctor_chat_messages_guard();
            SQL);
        $this->change('call_messages_guard', self::CALL_DOOR_NOW, self::CALL_DOOR);
        foreach (self::DOORS as $guard => [$before, $door]) {
            $this->change($guard, $door.$before, $before);
        }
        DB::unprepared('ALTER TABLE consults DROP COLUMN words_gone_at;
            ALTER TABLE prescription_versions DROP COLUMN emptied_at;
            ALTER TABLE prescriptions DROP COLUMN emptied_at;
            DROP FUNCTION health_record_may_end(uuid, timestamptz);');
    }

    /** Changes one place of a guard and leaves every other word of it as the migration before wrote it. */
    private function change(string $guard, string $from, string $to): void
    {
        $body = (string) DB::scalar('SELECT pg_get_functiondef(?::regproc)', [$guard]);
        if (substr_count($body, $from) !== 1) {
            throw new RuntimeException("025041: {$guard} is not the one this migration knows.");
        }
        DB::connection()->getPdo()->exec(str_replace($from, $to, $body));
    }
};
