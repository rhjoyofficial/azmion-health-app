<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Modules\Booking\Enums\RefundReason;

/* Why money goes back stands on the pages of the patient and of the office: never a raw key (plan-WP-12 decision 29). */

it('has a word for every reason, in both languages', function (RefundReason $reason): void {
    foreach (['bn', 'en'] as $locale) {
        app()->setLocale($locale);
        $key = "booking.refund.reason.{$reason->value}";

        expect(Words::get($key))->not->toBe($key)->not->toBe('');
    }
})->with(RefundReason::cases());
