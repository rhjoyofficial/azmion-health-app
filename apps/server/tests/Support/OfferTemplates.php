<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Notify\Models\NotificationTemplate;

/**
 * The notices of the fee offers as test templates, until the lead's seeder holds the real ones (plan-WP-11 decision 51). The
 * body says every value the code gives, so a test reads what a notice may ever show.
 */
final class OfferTemplates
{
    /** @var array<string, string> key => body */
    public const array BODIES = [
        'doctor.fee_offer_made' => '{{fee}} from {{day}}',
        'doctor.fee_offer_countered' => '{{fee}} from {{day}}',
        'doctor.fee_offer_accepted' => '{{fee}} from {{day}}',
        'doctor.fee_offer_declined' => '{{fee}}',
        'doctor.fee_offer_withdrawn' => '{{fee}}',
        'doctor.fee_future_withdrawn' => '{{fee}} from {{day}}',
        'staff.fee_offer_waiting' => 'There is news',
    ];

    public static function add(): void
    {
        foreach (self::BODIES as $key => $body) {
            if (NotificationTemplate::query()->where('key', $key)->exists()) {
                continue;
            }
            foreach (['bn', 'en'] as $locale) {
                NotificationTemplate::query()->create([
                    'key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'version' => 1, 'status' => 'published',
                    'title' => 'Fees', 'body' => $body, 'edited_by' => NotificationTemplate::SEEDED_BY,
                ]);
            }
        }
    }
}
