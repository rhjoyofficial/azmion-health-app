<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;

/* The letters in front of a number are a setting (plan-WP-13 decision 34). */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
});

it('writes the new letters on the next paper, and the count goes on', function (): void {
    $issue = app(IssuePaper::class);
    $first = $issue->ofBasket(Papers::bought()->id)[0];
    Pay::set('documents.number_prefix', ['receipt' => 'DRD', 'invoice' => 'INV', 'credit_note' => 'CRN', 'prescription' => 'RX']);
    // A worker that runs for days, with the letters of before in its memory.
    $second = $issue->ofBasket(Papers::bought()->id)[0];

    expect([$first->refresh()->number, $second->number])->toBe(['RCT-2027-000001', 'DRD-2027-000002']);
});

it('refuses the same letters for two kinds, and letters that another kind has had', function (array $letters): void {
    Pay::set('documents.number_prefix', ['receipt' => 'DRD', 'invoice' => 'INV', 'credit_note' => 'CRN', 'prescription' => 'RX']);

    expect(fn () => Pay::set('documents.number_prefix', $letters))->toThrow(InvalidSettingValue::class);
})->with([
    'two the same' => [['receipt' => 'DRD', 'invoice' => 'DRD', 'credit_note' => 'CRN', 'prescription' => 'RX']],
    'the old ones of the receipt' => [['receipt' => 'DRD', 'invoice' => 'RCT', 'credit_note' => 'CRN', 'prescription' => 'RX']],
    'the ones of the prescription' => [['receipt' => 'DRD', 'invoice' => 'INV', 'credit_note' => 'RX', 'prescription' => 'PRE']],
]);
