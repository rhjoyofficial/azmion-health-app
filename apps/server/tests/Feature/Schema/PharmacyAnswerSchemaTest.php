<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Migration 022010 (plan-WP-22 decisions 3, 4 and 6): what a pharmacy has of an order, and a parcel somebody has to phone about.

beforeEach(function (): void {
    $this->order = ServiceOrder::factory()->medicine()->create(['total_taka' => 0]);
    $this->line = ServiceOrderItem::factory()->create(['order_id' => $this->order->id, 'partner_service_id' => null, 'medicine_id' => Medicine::factory(), 'unit_price_taka' => 0]);
});

it('takes the answers of a pharmacy', function (array $values): void {
    schemaAccepts(fn () => ServiceOrderItem::query()->whereKey($this->line->id)->update($values));
})->with([
    'has it' => [['is_available' => true, 'pieces' => 10, 'unit_price_taka' => 90, 'line_total_taka' => 90]],
    'has it, not counted' => [['is_available' => true, 'unit_price_taka' => 90, 'line_total_taka' => 90]],
    'does not have it' => [['is_available' => false]],
]);

it('refuses what no pharmacy can mean', function (array $values, string $check): void {
    schemaRefuses(fn () => ServiceOrderItem::query()->whereKey($this->line->id)->update($values), $check);
})->with([
    'no pieces' => [['is_available' => true, 'pieces' => 0], 'service_order_items_pieces_check'],
    'pieces of what it does not have' => [['is_available' => false, 'pieces' => 3], 'service_order_items_pieces_check'],
    'pieces without an answer' => [['pieces' => 3], 'service_order_items_pieces_check'],
    'a price for what it does not have' => [['is_available' => false, 'unit_price_taka' => 5, 'line_total_taka' => 5], 'service_order_items_missing_check'],
]);

it('takes no answer on a line of a price list and no call about a lab', function (): void {
    $lab = ServiceOrder::factory()->create();
    $test = ServiceOrderItem::factory()->create(['order_id' => $lab->id]);

    schemaRefuses(fn () => ServiceOrderItem::query()->whereKey($test->id)->update(['is_available' => true]), 'service_order_items_answer_check');
    schemaRefuses(fn () => ServiceOrder::query()->whereKey($lab->id)->update(['call_due_at' => CarbonImmutable::now()]), 'service_orders_call_check');
    schemaAccepts(fn () => ServiceOrder::query()->whereKey($this->order->id)->update(['call_due_at' => CarbonImmutable::now()]));
});
