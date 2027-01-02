<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/**
 * The addresses of paying, as paths: the browser puts its own host in front, so nothing is built from a request (OutboundLinksTest). The
 * routes are in routes/web-pay.php.
 */
final class PayAddress
{
    /** Decide how to pay, with the lines and the sum. */
    public static function pay(string $personId, string $bookingId): string
    {
        return "/app/people/{$personId}/bookings/{$bookingId}/pay";
    }

    /** The same page for an order at a partner (WP-22). */
    public static function order(string $personId, string $orderId): string
    {
        return self::orderPage($personId, $orderId).'/pay';
    }

    /** The order itself: its page is in the Services module. */
    public static function orderPage(string $personId, string $orderId): string
    {
        return "/app/people/{$personId}/orders/{$orderId}";
    }

    /** The same page for a talk that goes to a doctor on duty for a fee (WP-21). */
    public static function chat(string $personId, string $chatId): string
    {
        return "/app/people/{$personId}/doctor-chats/{$chatId}/pay";
    }

    /** The talk itself: its page is in the DoctorPortal module. */
    public static function chatPage(string $chatId): string
    {
        return "/app/doctor-chats/{$chatId}";
    }

    /** The same page for an open amount, paid alone. */
    public static function due(string $dueId): string
    {
        return "/app/dues/{$dueId}/pay";
    }

    /** One of "my payments", where the login that paid asks for its money back. */
    public static function payment(string $checkoutId): string
    {
        return "/app/payments/{$checkoutId}";
    }

    /** "We are asking the bank": where a payer lands after the page of the bank. */
    public static function wait(string $paymentId): string
    {
        return "/app/payments/{$paymentId}/wait";
    }

    /** The bank page of our own, for a developer's computer. */
    public static function practiceBank(string $paymentId): string
    {
        return "/practice-bank/{$paymentId}";
    }
}
