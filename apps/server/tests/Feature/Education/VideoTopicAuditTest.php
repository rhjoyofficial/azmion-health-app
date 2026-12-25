<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Modules\Education\Models\HealthVideoTopic;
use Illuminate\Support\Facades\DB;
use Tests\Support\VideoFixtures;

// A topic is a public word, no health data of anybody: whoever reads its history has to see what it was called before.
it('keeps the words of a topic readable in the audit', function (): void {
    VideoFixtures::boot();
    VideoFixtures::onAdmin('ML');
    $topic = HealthVideoTopic::factory()->create();
    $before = ['key' => 'sample_heart', 'name_bn' => 'হৃদরোগ', 'name_en' => 'Heart', 'sort' => 1, 'is_active' => true];
    $after = ['name_en' => 'Heart and blood', 'sort' => 2, 'is_active' => false] + $before;

    app(AuditLogger::class)->audit('video_topic.changed', $topic, $before, $after);

    $row = DB::table('audit_logs')->where('subject_id', $topic->id)->where('action', 'video_topic.changed')->sole();
    expect(json_decode((string) $row->before, true))->toEqual($before)
        ->and(json_decode((string) $row->after, true))->toEqual($after);
});
