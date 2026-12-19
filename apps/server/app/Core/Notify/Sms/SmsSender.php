<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

/**
 * Sends one SMS (the phone code of plan-WP-07 decision 8, and the SMS channel of security notices). No SMS gateway
 * exists in this build (K6): the only real sender is the log-only one, bound on a developer PC with sample mode on;
 * everywhere else UnavailableSmsSender answers "unavailable" and nothing is stored or shown.
 */
interface SmsSender
{
    /** Decided from the binding alone, before any account lookup (R3): false = answer 503 `sms_unavailable`. */
    public function available(): bool;

    /**
     * @param  string  $to  E.164 phone (`+8801XXXXXXXXX`)
     * @param  string  $templateKey  what the message is (`otp.sign_in`, `security.pin_locked`, ...)
     *
     * @throws SmsUnavailable when no sender can deliver
     */
    public function send(string $to, string $body, string $templateKey): void;
}
