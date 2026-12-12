<?php

declare(strict_types=1);

namespace Database\Seeders\Core;

use App\Core\Notify\Models\NotificationTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Two published in-app templates (Bangla and English) of one neutral key, so the Notifier can be tried on a fresh
 * database. The real message templates come with their modules (booking.confirmed, rx.signed, ...).
 *
 * Insert-or-skip by (key, channel, locale, version): a published version is frozen once sent (the database refuses a
 * change), so new wording is a new version here, never an edit of this one.
 */
final class NotificationTemplateSeeder extends Seeder
{
    public const string KEY = 'system.test_message';

    public function run(): void
    {
        $rows = array_map(fn (array $row): array => $row + [
            'key' => self::KEY,
            'channel' => 'in_app',
            'version' => 1,
            'status' => 'published',
            'edited_by' => NotificationTemplate::SEEDED_BY,
            'created_at' => DB::raw('now()'),
            'updated_at' => DB::raw('now()'),
        ], [
            ['locale' => 'bn', 'title' => 'পরীক্ষার বার্তা', 'body' => '{{name}}, এটি একটি পরীক্ষার বার্তা।'],
            ['locale' => 'en', 'title' => 'Test message', 'body' => '{{name}}, this is a test message.'],
        ]);

        DB::table('notification_templates')->insertOrIgnore($rows);
    }
}
