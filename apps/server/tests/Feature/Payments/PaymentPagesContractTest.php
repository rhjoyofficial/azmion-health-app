<?php

declare(strict_types=1);

use Tests\Support\PaymentPagesContract;

/*
 * The props of the pages of WP-13a (types/payment-pages.d.ts) can be read by a test, and hold nothing that a payer or finance may not see.
 */

it('names every page of 13a with a type that can be read', function (): void {
    $pages = PaymentPagesContract::components();
    expect(array_keys($pages))->toBe(['dev/practice-bank', 'patient/payments/pay', 'patient/payments/wait', 'patient/payments/index', 'patient/payments/show',
        'patient/payments/wallet', 'patient/payments/dues',
        'admin/money/index', 'admin/money/payments', 'admin/money/payment', 'admin/money/refunds', 'admin/money/papers',
        'admin/money/dues', 'admin/money/wallet-payouts']);
    foreach (array_keys($pages) as $page) {
        // An empty page is wrong in every field it must have.
        expect(PaymentPagesContract::mismatches($page, []))->not->toBe([], $page);
    }
});

it('holds no word of health and no phone', function (): void {
    $source = (string) preg_replace('#//[^\n]*|/\*.*?\*/#s', '', (string) file_get_contents(resource_path('js/types/payment-pages.d.ts')));
    // The refusal of the PIN has this name on every page.
    $source = str_replace('problem: AuthProblem | null;', '', $source);
    expect($source)->not->toMatch('/speciality|specialty|symptom|problem\w*:|intake|phone|doctorName|personName/i');
});
