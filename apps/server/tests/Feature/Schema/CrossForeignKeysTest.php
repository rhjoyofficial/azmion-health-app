<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\AiDraft;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Prescriptions\Models\PrescriptionShare;
use App\Modules\Services\Models\EntitlementUsage;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * The foreign keys that join the WP-05 groups to each other and the 14 WP-03 / WP-04 columns that waited for a WP-05
 * table (plan-WP-05 decisions 3, 5 and 8, review item R20), migration 2026_12_14_001900. Each FK is checked by name
 * (columns, target, action, deferral), and every composite or guarded one refuses a mismatch.
 */

function xfkCommitChecks(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

/** $write is refused when the deferred checks fire (as at COMMIT); the checks are deferred again afterwards. */
function xfkRefusesAtCommit(Closure $write, string $message): void
{
    schemaRefuses(function () use ($write): void {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $write();
        xfkCommitChecks();
    }, $message);
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

function xfkAcceptsAtCommit(Closure $write): void
{
    schemaAccepts(function () use ($write): void {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $write();
        xfkCommitChecks();
    });
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** @return array{columns: string, target: string, target_columns: string, on_delete: string, deferred: bool}|null */
function xfkConstraint(string $table, string $name): ?array
{
    $row = DB::selectOne(
        "SELECT (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY k(attnum, ord)
                 JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) AS columns,
                c.confrelid::regclass::text AS target,
                (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.confkey) WITH ORDINALITY k(attnum, ord)
                 JOIN pg_attribute a ON a.attrelid = c.confrelid AND a.attnum = k.attnum) AS target_columns,
                c.confdeltype AS on_delete, c.condeferrable AND c.condeferred AS deferred
         FROM pg_constraint c WHERE c.contype = 'f' AND c.conrelid = ?::regclass AND c.conname = ?",
        [$table, $name],
    );

    return $row === null ? null : [
        'columns' => $row->columns, 'target' => $row->target, 'target_columns' => $row->target_columns,
        'on_delete' => $row->on_delete, 'deferred' => (bool) $row->deferred,
    ];
}

describe('2026_12_14_001900: the FKs into WP-05 tables', function (): void {
    // ON DELETE: r = RESTRICT, n = SET NULL, a = NO ACTION (the R20 back FKs, deferred to COMMIT).
    it('has each FK with its columns, target, action and deferral', function (string $table, string $name, string $columns, string $target, string $targetColumns, string $onDelete, bool $deferred): void {
        expect(xfkConstraint($table, $name))->toBe([
            'columns' => $columns, 'target' => $target, 'target_columns' => $targetColumns, 'on_delete' => $onDelete, 'deferred' => $deferred,
        ]);
    })->with([
        'bookings -> entitlement_usages (R20)' => ['bookings', 'bookings_entitlement_usage_foreign', 'entitlement_usage_id,id', 'entitlement_usages', 'id,booking_id', 'a', true],
        'voice_notes -> ai_drafts' => ['voice_notes', 'voice_notes_summary_draft_id_foreign', 'summary_draft_id', 'ai_drafts', 'id', 'n', false],
        'prescription_versions -> ai_drafts' => ['prescription_versions', 'prescription_versions_ai_draft_id_foreign', 'ai_draft_id', 'ai_drafts', 'id', 'r', false],
        'consult_notes -> ai_drafts (same consult)' => ['consult_notes', 'consult_notes_ai_draft_foreign', 'ai_draft_id,consult_id', 'ai_drafts', 'id,consult_id', 'r', false],
        'prescription_shares -> partners' => ['prescription_shares', 'prescription_shares_partner_id_foreign', 'partner_id', 'partners', 'id', 'r', false],
        'prescription_shares -> service_orders (same partner)' => ['prescription_shares', 'prescription_shares_service_order_foreign', 'service_order_id,partner_id', 'service_orders', 'id,partner_id', 'r', false],
        'vault_items -> service_orders (same person)' => ['vault_items', 'vault_items_service_order_foreign', 'service_order_id,person_id', 'service_orders', 'id,person_id', 'r', false],
        'hospitals -> partners' => ['hospitals', 'hospitals_partner_id_foreign', 'partner_id', 'partners', 'id', 'r', false],
        'critical_alerts -> doctor_chats' => ['critical_alerts', 'critical_alerts_doctor_chat_id_foreign', 'doctor_chat_id', 'doctor_chats', 'id', 'r', false],
        'checkouts -> loyalty_tiers' => ['checkouts', 'checkouts_loyalty_tier_id_foreign', 'loyalty_tier_id', 'loyalty_tiers', 'id', 'r', false],
        'patient_dues -> booking_interventions (same booking)' => ['patient_dues', 'patient_dues_booking_intervention_foreign', 'booking_intervention_id,booking_id', 'booking_interventions', 'id,booking_id', 'r', false],
        'booking_interventions -> patient_dues (R20)' => ['booking_interventions', 'booking_interventions_patient_due_foreign', 'patient_due_id,id', 'patient_dues', 'id,booking_intervention_id', 'a', true],
        'doctor_chats -> ai_chat_sessions' => ['doctor_chats', 'doctor_chats_ai_chat_session_id_foreign', 'ai_chat_session_id', 'ai_chat_sessions', 'id', 'r', false],
        'ai_chat_messages -> doctor_chats (same session)' => ['ai_chat_messages', 'ai_chat_messages_doctor_chat_foreign', 'doctor_chat_id,session_id', 'doctor_chats', 'id,ai_chat_session_id', 'r', false],
        'token_earn_rules -> partner_services' => ['token_earn_rules', 'token_earn_rules_partner_service_id_foreign', 'partner_service_id', 'partner_services', 'id', 'r', false],
    ]);
});

describe('2026_12_14_001900: composite FKs refuse a mismatch', function (): void {
    it('ties a booking to an entitlement usage for that booking, checked at COMMIT (R20 insert order)', function (): void {
        $booking = Booking::factory()->create();
        $own = EntitlementUsage::factory()->create(['person_id' => $booking->person_id, 'booking_id' => $booking->id]);
        $other = Booking::factory()->create(['person_id' => $booking->person_id]);
        $foreign = EntitlementUsage::factory()->create(['person_id' => $other->person_id, 'booking_id' => $other->id]);

        xfkRefusesAtCommit(fn () => $booking->refresh()->update(['entitlement_usage_id' => $foreign->id]), 'bookings_entitlement_usage_foreign');
        xfkAcceptsAtCommit(fn () => $booking->refresh()->update(['entitlement_usage_id' => $own->id]));
    });

    it('ties a signed note\'s AI draft to the same consult', function (): void {
        $note = ConsultNote::factory()->create();
        $foreign = AiDraft::factory()->forConsult()->create();
        $own = AiDraft::factory()->forConsult()->create(['consult_id' => $note->consult_id]);

        schemaRefuses(fn () => $note->refresh()->update(['ai_draft_id' => $foreign->id]), 'consult_notes_ai_draft_foreign');
        schemaAccepts(fn () => $note->refresh()->update(['ai_draft_id' => $own->id]));
    });

    it('ties a prescription share\'s service order to the same partner', function (): void {
        $pharmacy = Partner::factory()->kind('pharmacy')->create();
        $own = ServiceOrder::factory()->medicine()->create(['partner_id' => $pharmacy->id]);
        $foreign = ServiceOrder::factory()->medicine()->create();

        schemaRefuses(fn () => PrescriptionShare::factory()->create(['partner_id' => $pharmacy->id, 'service_order_id' => $foreign->id]), 'prescription_shares_service_order_foreign');
        schemaAccepts(fn () => PrescriptionShare::factory()->create(['partner_id' => $pharmacy->id, 'service_order_id' => $own->id]));
    });

    it('ties a vault item\'s service order to the same person', function (): void {
        $item = VaultItem::factory()->create();
        $foreign = ServiceOrder::factory()->create();
        $own = ServiceOrder::factory()->create(['person_id' => $item->person_id]);

        schemaRefuses(fn () => $item->refresh()->update(['service_order_id' => $foreign->id]), 'vault_items_service_order_foreign');
        schemaAccepts(fn () => $item->refresh()->update(['service_order_id' => $own->id]));
    });

    it('ties a due to an intervention on the same booking, and the intervention back to its own due at COMMIT', function (): void {
        $intervention = BookingIntervention::factory()->create();
        $other = BookingIntervention::factory()->create();

        schemaRefuses(fn () => PatientDue::factory()->create(['booking_intervention_id' => $intervention->id,
            'booking_id' => $other->booking_id, 'person_id' => Booking::query()->whereKey($other->booking_id)->value('person_id')]),
            'patient_dues_booking_intervention_foreign');
        $due = PatientDue::factory()->create([
            'booking_intervention_id' => $intervention->id,
            'booking_id' => $intervention->booking_id,
            'person_id' => Booking::query()->whereKey($intervention->booking_id)->value('person_id'),
        ]);
        $otherDue = PatientDue::factory()->create();

        xfkRefusesAtCommit(fn () => $intervention->refresh()->update(['patient_due_id' => $otherDue->id]), 'booking_interventions_patient_due_foreign');
        xfkAcceptsAtCommit(fn () => $intervention->refresh()->update(['patient_due_id' => $due->id]));
    });

    it('ties an AI chat message\'s doctor chat to the same AI chat session', function (): void {
        $session = AiChatSession::factory()->create();
        $chat = DoctorChat::factory()->create(['ai_chat_session_id' => $session->id, 'person_id' => $session->person_id]);
        $otherChat = DoctorChat::factory()->create(['ai_chat_session_id' => AiChatSession::factory()->create()->id]);

        schemaRefuses(fn () => AiChatMessage::factory()->create(['session_id' => $session->id, 'doctor_chat_id' => $otherChat->id]), 'ai_chat_messages_doctor_chat_foreign');
        schemaAccepts(fn () => AiChatMessage::factory()->create(['session_id' => $session->id, 'doctor_chat_id' => $chat->id]));
    });
});

describe('2026_12_14_001900: a prescription goes only to a pharmacy (decision 3)', function (): void {
    it('refuses a partner of another kind and accepts a pharmacy', function (): void {
        $lab = Partner::factory()->kind('lab')->create();
        $pharmacy = Partner::factory()->kind('pharmacy')->create();

        schemaRefuses(fn () => PrescriptionShare::factory()->create(['partner_id' => $lab->id]), 'is a lab, not a pharmacy');
        $share = PrescriptionShare::factory()->create(['partner_id' => $pharmacy->id]);
        schemaRefuses(fn () => $share->refresh()->update(['partner_id' => $lab->id]), 'is a lab, not a pharmacy');
    });
});

describe('2026_12_14_001900: loyalty discounts (decision 8)', function (): void {
    it('refuses a loyalty discount without a tier', function (): void {
        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_discount_taka' => 3, 'total_taka' => 497]),
            'checkouts_loyalty_tier_check');
    });

    it('refuses a tier that does not apply to the checkout\'s purpose, and a discount above its cap', function (): void {
        $chatOnly = LoyaltyTier::factory()->create(['applies_to' => ['doctor_chat']]);
        // discount_bp 2000 (100 taka of 500), so the 50 taka cap is the bound that bites here.
        $booking = LoyaltyTier::factory()->create(['applies_to' => ['booking', 'plan'], 'max_discount_taka' => 50, 'discount_bp' => 2000]);

        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $chatOnly->id,
            'loyalty_discount_taka' => 3, 'total_taka' => 497]), 'does not apply to booking');
        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $booking->id,
            'loyalty_discount_taka' => 51, 'total_taka' => 449]), 'above the tier cap of 50 taka');
        schemaAccepts(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $booking->id,
            'loyalty_discount_taka' => 50, 'total_taka' => 450]));
    });

    it('accepts a tier with no cap, and a tier named with no discount', function (): void {
        $uncapped = LoyaltyTier::factory()->create(['max_discount_taka' => null, 'discount_bp' => 4000]);

        schemaAccepts(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $uncapped->id,
            'loyalty_discount_taka' => 200, 'total_taka' => 300]));
        schemaAccepts(fn () => Checkout::factory()->create(['loyalty_tier_id' => $uncapped->id]));
    });

    it('bounds the discount by discount_bp x subtotal, rounded half up in whole taka as coupons (verifier round 1 LOW 5)', function (): void {
        $third = LoyaltyTier::factory()->create(['max_discount_taka' => null, 'discount_bp' => 333]);
        $quarter = LoyaltyTier::factory()->create(['max_discount_taka' => null, 'discount_bp' => 2500]);

        // 3.33% of 500 = 16.65 -> 17 taka; 25% of 10 = 2.5 -> 3 taka (half up).
        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $third->id,
            'loyalty_discount_taka' => 18, 'total_taka' => 482]), 'above discount_bp');
        schemaAccepts(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $third->id,
            'loyalty_discount_taka' => 17, 'total_taka' => 483]));
        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 10, 'loyalty_tier_id' => $quarter->id,
            'loyalty_discount_taka' => 4, 'total_taka' => 6]), 'above discount_bp');
        schemaAccepts(fn () => Checkout::factory()->create(['subtotal_taka' => 10, 'loyalty_tier_id' => $quarter->id,
            'loyalty_discount_taka' => 3, 'total_taka' => 7]));
    });

    it('checks the bound again when the subtotal or the discount changes', function (): void {
        $tier = LoyaltyTier::factory()->create(['max_discount_taka' => null, 'discount_bp' => 1000]);
        $checkout = Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $tier->id,
            'loyalty_discount_taka' => 50, 'total_taka' => 450]);

        schemaRefuses(fn () => $checkout->refresh()->update(['subtotal_taka' => 400, 'total_taka' => 350]), 'above discount_bp');
        schemaRefuses(fn () => $checkout->refresh()->update(['loyalty_discount_taka' => 51, 'total_taka' => 449]), 'above discount_bp');
        schemaAccepts(fn () => $checkout->refresh()->update(['subtotal_taka' => 400, 'loyalty_discount_taka' => 40, 'total_taka' => 360]));
    });

    it('takes only an active tier inside its validity window [valid_from, valid_to) at checkout (verifier round 1 LOW 5)', function (): void {
        $off = LoyaltyTier::factory()->create(['is_active' => false]);
        $later = LoyaltyTier::factory()->create(['valid_from' => CarbonImmutable::now()->addDay()]);
        $ended = LoyaltyTier::factory()->create(['valid_from' => CarbonImmutable::now()->subDays(3), 'valid_to' => CarbonImmutable::now()->subDay()]);
        $live = LoyaltyTier::factory()->create(['valid_from' => CarbonImmutable::now()->subDays(3), 'valid_to' => CarbonImmutable::now()->addDay()]);

        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $off->id,
            'loyalty_discount_taka' => 5, 'total_taka' => 495]), 'is not active');
        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $later->id,
            'loyalty_discount_taka' => 5, 'total_taka' => 495]), 'is not valid now');
        schemaRefuses(fn () => Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $ended->id,
            'loyalty_discount_taka' => 5, 'total_taka' => 495]), 'is not valid now');
        $checkout = Checkout::factory()->create(['subtotal_taka' => 500, 'loyalty_tier_id' => $live->id,
            'loyalty_discount_taka' => 5, 'total_taka' => 495]);
        schemaRefuses(fn () => $checkout->refresh()->update(['loyalty_tier_id' => $off->id]), 'is not active');

        // A checkout keeps the tier it was priced with: switching the tier off later does not undo it.
        $live->update(['is_active' => false]);
        schemaAccepts(fn () => $checkout->refresh()->update(['loyalty_discount_taka' => 4, 'total_taka' => 496]));
    });
});

describe('2026_12_14_001900 down: rolling back to zero (verifier round 1 LOW 2)', function (): void {
    // WP-07 (2026_12_15_002000) dropped the starter columns; a real rollback runs its down() first, which puts them
    // back empty and nullable. Both steps run inside a savepoint that is rolled back, so the schema stays as it is.
    it('refuses early, naming sample:reset, while users the starter users table cannot hold are left', function (): void {
        User::factory()->create();
        // 003090 checks a new login at commit. A real rollback starts after that commit; here the check is made now.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $starter = require database_path('migrations/2026_12_15_002000_remove_starter_sign_in.php');
        $migration = require database_path('migrations/2026_12_14_001900_add_wp05_cross_foreign_keys.php');

        schemaRefuses(function () use ($starter, $migration): void {
            $starter->down();
            $migration->down();
        }, 'run php artisan sample:reset first');
        expect(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conname = 'checkouts_loyalty_tier_check'"))->toBe(1);
    });
    it('lets the rollback through when only the system actor has no password (its own migration removes it first)', function (): void {
        expect(DB::table('users')->pluck('id')->all())->toBe([SystemActor::ID]);
        $starter = require database_path('migrations/2026_12_15_002000_remove_starter_sign_in.php');
        $migration = require database_path('migrations/2026_12_14_001900_add_wp05_cross_foreign_keys.php');

        expect(fn () => DB::transaction(function () use ($starter, $migration): void {
            $starter->down();
            $migration->down();
            throw new RuntimeException('rolled back on purpose');
        }))->toThrow(RuntimeException::class, 'rolled back on purpose');
        expect(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conname = 'checkouts_loyalty_tier_check'"))->toBe(1);
    });
});
