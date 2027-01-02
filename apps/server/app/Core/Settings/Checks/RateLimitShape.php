<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 2.10 `rate_limits.<limiter>` (spec/03 section 8.3): a value keeps the shape of its default, so the limiter
 * code can read it. A pair is [count, minutes]; an object names one pair (or one count, for ai_helper's hour and
 * day) per caller, with the default's keys exactly, except `per_ip`, which may be left out (RateLimits then counts 60 per
 * 60 minutes per IP; plan-WP-07 B-A5). Counts 1 to 10000 come from the definition; minutes are 1 to 1440.
 */
final class RateLimitShape implements CrossSettingCheck
{
    public const array LIMITERS = [
        'otp_send', 'otp_verify', 'pin_verify', 'second_step', 'two_factor', 'api', 'public', 'qr_verify',
        'booking_write', 'upload', 'ai_helper', 'hw_lookup', 'webhooks', 'exports',
        'media', // plan-WP-09 decision 28: pictures, per IP only
        'site', 'site_search', // plan-WP-10 decision 10: website pages, and doctor searches on top; per IP only
        'site_video', // plan-WP-10 decision 24a: pieces of public health videos, per IP only
        // plan-WP-08 decision 41: per inviter, per invitee phone (counted in the Action), per account, per staff user.
        'invites', 'invite_sms', 'nid_save', 'patient_lookup',
        'upload_pages', 'vault_files', 'vault_values', // plan-WP-18 decision 47: pages sent, pictures and PDFs opened, values typed, per user
        'doctor_registration', // plan-WP-11 decision 5: new doctor applications, per IP only
        'danger_check', // plan-WP-12 decision 11: never the bucket of bookings, or ten bookings would shut the emergency page
        // plan-WP-23 decision 25: pieces of a film sent, plays and pieces watched, reports; all three per person.
        'video_upload', 'video_play', 'video_reports',
        'qr_check_number', // plan-WP-17 decision 41: wrong six-digit numbers, counted in the page that checks a paper
        'otp_number_day', // plan-WP-15 decision 6: codes to one number in 24 hours, counted beside otp_send
        'support_write', 'support_number', 'contact', // plan-WP-15 decision 41: messages to support and complaints per user, whole numbers shown to one of our people; the contact page per IP only
        'call_token', 'call_write', 'call_numbers', 'call_code', 'webhook_calls', // plan-WP-16: per user; the code also per IP; the call server per IP
        'service_orders', 'partner_actions', // plan-WP-22: orders placed at partners, and what a partner does with them, per user
        'emergency_access', // plan-WP-19 decision 22: records opened in an emergency, per user
        'birth_date_tries', // plan-WP-26: new birth dates of one person, per login, counted in BirthDateTries
        'coupon_check', // plan-WP-14 decision 8: wrong discount codes, per login and per IP, counted in the class that reads a code
    ];

    private const int MAX_MINUTES = 1440;

    /** The member a value may leave out (B-A5). */
    private const string OPTIONAL = 'per_ip';

    public function keys(): array
    {
        return array_map(fn (string $limiter): string => "rate_limits.{$limiter}", self::LIMITERS);
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $default = SettingDefinition::query()->find($key)?->default_value;

        return self::shapeProblem($value, $default, '');
    }

    private static function shapeProblem(mixed $value, mixed $default, string $where): ?string
    {
        $at = $where === '' ? '' : "{$where} ";

        if (is_int($default)) {
            return is_int($value) ? null : "{$at}must be a count";
        }
        if (is_array($default) && array_is_list($default)) {
            if (! is_array($value) || ! array_is_list($value) || count($value) !== 2 || ! is_int($value[0]) || ! is_int($value[1])) {
                return "{$at}must be a pair [count, minutes]";
            }

            return $value[1] <= self::MAX_MINUTES ? null : "{$at}minutes must be at most ".self::MAX_MINUTES;
        }
        if (is_array($default)) {
            $want = array_map(strval(...), array_keys($default));
            sort($want);
            if (! is_array($value) || ($value !== [] && array_is_list($value))) {
                return "{$at}must be an object with the keys ".implode(', ', $want);
            }
            $have = array_map(strval(...), array_keys($value));
            sort($have);
            $needed = in_array(self::OPTIONAL, $have, true) ? $want : array_values(array_diff($want, [self::OPTIONAL]));
            if ($needed !== $have) {
                return "{$at}must have exactly the keys ".implode(', ', $want);
            }
            foreach ($default as $name => $part) {
                if (! array_key_exists($name, $value)) {
                    continue; // the optional per_ip, left out
                }
                $problem = self::shapeProblem($value[$name], $part, (string) $name);
                if ($problem !== null) {
                    return $problem;
                }
            }

            return null;
        }

        return null; // no default to compare with: the definition seed is missing
    }
}
