<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\UserDataSection;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use App\Modules\Education\Models\HealthVideoStatement;

/**
 * What a login gets of its own (plan-WP-23 decision 30): a doctor the own videos with the promises, everybody the own reports. Watching is
 * in no table with a person, so there is nothing to give. Nothing is erased here: a report is about a video and points at the emptied
 * login until its years are over, and the videos of a doctor belong to the record of the doctor.
 */
final class VideoDataSection implements UserDataSection
{
    public const string KEY = 'education.videos';

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['health_video_reports', 'health_video_events'];
    }

    public function exportForUser(string $userId): array
    {
        $videos = HealthVideo::query()->where('publisher_type', 'doctor')->where('uploaded_by', $userId)->with('topic')->orderBy('created_at')->orderBy('id')->get();
        $promised = HealthVideoStatement::query()->whereIn('video_id', $videos->pluck('id'))->orderBy('accepted_at')->pluck('accepted_at', 'video_id');
        $reports = HealthVideoReport::query()->where('reporter_user_id', $userId)->with('video')->orderBy('created_at')->orderBy('id')->get();
        if ($videos->isEmpty() && $reports->isEmpty()) {
            return [];
        }

        return [
            'videos' => array_values($videos->map(fn (HealthVideo $video): array => [
                'title' => $video->title, 'description' => $video->description, 'topic' => VideoTopics::name($video->topic), 'language' => $video->language,
                'state' => $video->status, 'seconds' => $video->duration_seconds, 'public_website_allowed' => $video->public_allowed,
                'created_at' => $video->created_at->toIso8601ZuluString(), 'submitted_at' => $video->submitted_at?->toIso8601ZuluString(),
                'promised_at' => $promised->get($video->id)?->toIso8601ZuluString(), 'published_at' => $video->published_at?->toIso8601ZuluString(),
                'taken_off_at' => $video->unpublished_at?->toIso8601ZuluString(), 'taken_off_reason' => $video->unpublish_reason,
            ])->all()),
            'reports' => array_values($reports->map(fn (HealthVideoReport $report): array => [
                'video' => $report->video?->title, 'reason' => $report->reason, 'note' => $report->note, 'state' => $report->status,
                'sent_at' => $report->created_at->toIso8601ZuluString(),
            ])->all()),
        ];
    }

    public function eraseForUser(string $userId, ErasureRun $run): void {}
}
