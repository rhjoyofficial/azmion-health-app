<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M08 documents (spec/02 section 9; FR-PAY-05, lead decision G17): invoice_number_counters, invoices,
 * invoice_lines.
 *
 * - invoice_number_counters (plan decision 9, spec change): one row per number series (kind, year), primary key
 *   (kind, year), no uuid (listed as a keyed table in SchemaConventionsTest). The issuing Action (WP-13) locks the
 *   row; its first use is an INSERT ... ON CONFLICT (plan LOW). invoice_number_counters_guard (extra) keeps the
 *   series gap-free: the key never changes, last_no only moves up by exactly one, a counter is never deleted, and
 *   TRUNCATE is refused. No model: like role_permissions, the Action reads it with a query (no uuid key).
 * - invoices: spec CHECKs and partial UNIQUEs, plus composite FKs (plan decision 4, R9): the payment and the
 *   refund belong to the invoice's checkout, and the invoice's person is the checkout's person.
 *   Extra CHECK: the number carries its series prefix (RCT- receipt, INV- invoice, CRN- credit note).
 *   pdf_file_id -> files RESTRICT (spec FK, default rule).
 * - invoice_lines: vat_class gets the checkout_lines list (spec gives the column, not the list). amount_taka is
 *   signed like checkout_lines (SchemaConventionsTest list).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE invoice_number_counters (
                kind text NOT NULL,
                year integer NOT NULL,
                last_no bigint NOT NULL DEFAULT 0,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT invoice_number_counters_pkey PRIMARY KEY (kind, year),
                CONSTRAINT invoice_number_counters_kind_check CHECK (kind IN ('invoice','receipt','credit_note')),
                CONSTRAINT invoice_number_counters_year_check CHECK (year BETWEEN 2000 AND 9999),
                CONSTRAINT invoice_number_counters_last_no_check CHECK (last_no >= 0)
            );

            CREATE OR REPLACE FUNCTION invoice_number_counters_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP IN ('DELETE','TRUNCATE') THEN
                    RAISE EXCEPTION 'invoice number counters are never removed (gap-free series)'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF (NEW.kind, NEW.year) IS DISTINCT FROM (OLD.kind, OLD.year) THEN
                    RAISE EXCEPTION 'invoice number counter %/%: the series never changes', OLD.kind, OLD.year
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.last_no NOT IN (OLD.last_no, OLD.last_no + 1) THEN
                    RAISE EXCEPTION 'invoice number counter %/% may only move from % to %, not to %', OLD.kind, OLD.year,
                        OLD.last_no, OLD.last_no + 1, NEW.last_no USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER invoice_number_counters_guard BEFORE UPDATE OR DELETE ON invoice_number_counters
                FOR EACH ROW EXECUTE FUNCTION invoice_number_counters_guard();
            CREATE TRIGGER invoice_number_counters_no_truncate BEFORE TRUNCATE ON invoice_number_counters
                FOR EACH STATEMENT EXECUTE FUNCTION invoice_number_counters_guard();

            CREATE TABLE invoices (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                number text NOT NULL,
                kind text NOT NULL,
                checkout_id uuid NOT NULL,
                payment_id uuid NULL,
                refund_id uuid NULL,
                person_id uuid NOT NULL,
                total_taka bigint NOT NULL,
                issued_at timestamptz(6) NOT NULL,
                pdf_file_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT invoices_checkout_person_foreign FOREIGN KEY (checkout_id, person_id)
                    REFERENCES checkouts (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT invoices_payment_checkout_foreign FOREIGN KEY (payment_id, checkout_id)
                    REFERENCES payments (id, checkout_id) ON DELETE RESTRICT,
                CONSTRAINT invoices_refund_checkout_foreign FOREIGN KEY (refund_id, checkout_id)
                    REFERENCES refunds (id, checkout_id) ON DELETE RESTRICT,
                CONSTRAINT invoices_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT invoices_pdf_file_id_foreign FOREIGN KEY (pdf_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT invoices_number_unique UNIQUE (number),
                CONSTRAINT invoices_kind_check CHECK (kind IN ('invoice','receipt','credit_note')),
                CONSTRAINT invoices_total_taka_check CHECK (total_taka >= 0),
                CONSTRAINT invoices_credit_note_refund_check CHECK (kind <> 'credit_note' OR refund_id IS NOT NULL),
                CONSTRAINT invoices_number_series_check CHECK (
                    (kind = 'receipt' AND number LIKE 'RCT-%') OR (kind = 'invoice' AND number LIKE 'INV-%')
                    OR (kind = 'credit_note' AND number LIKE 'CRN-%'))
            );
            -- One receipt and at most one invoice per payment; one credit note per refund.
            CREATE UNIQUE INDEX invoices_payment_kind_unique ON invoices (payment_id, kind) WHERE kind IN ('receipt','invoice');
            CREATE UNIQUE INDEX invoices_refund_credit_note_unique ON invoices (refund_id) WHERE kind = 'credit_note';
            -- Q: a person's documents (also serves the person_id foreign key).
            CREATE INDEX invoices_person_index ON invoices (person_id, issued_at DESC);
            CREATE INDEX invoices_checkout_index ON invoices (checkout_id, person_id);
            CREATE INDEX invoices_payment_index ON invoices (payment_id, checkout_id) WHERE payment_id IS NOT NULL;
            CREATE INDEX invoices_refund_index ON invoices (refund_id, checkout_id) WHERE refund_id IS NOT NULL;
            CREATE INDEX invoices_pdf_file_id_index ON invoices (pdf_file_id) WHERE pdf_file_id IS NOT NULL;

            CREATE TABLE invoice_lines (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                invoice_id uuid NOT NULL,
                description text NOT NULL,
                amount_taka bigint NOT NULL,
                vat_class text NOT NULL,
                sort smallint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT invoice_lines_invoice_id_foreign FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE CASCADE,
                CONSTRAINT invoice_lines_vat_class_check CHECK (vat_class IN ('exempt','taxable','none'))
            );
            CREATE INDEX invoice_lines_invoice_index ON invoice_lines (invoice_id, sort);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS invoice_lines;
            DROP TABLE IF EXISTS invoices;
            DROP TABLE IF EXISTS invoice_number_counters;
            DROP FUNCTION IF EXISTS invoice_number_counters_guard();
            SQL);
    }
};
