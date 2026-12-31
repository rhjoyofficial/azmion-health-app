<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Directory\VideoDoctor;
use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Education\Actions\Reports\AnswerReports;
use App\Modules\Education\Actions\Reports\ReportVideo;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The open reports, one line for each video, serious ones first (types/admin-video-reports.d.ts). No reader learns who reported, not even
 * that a name exists. Notes go to who may answer; about the own video a doctor with a staff login reads nothing but that it is there.
 */
final class ReportsPage
{
    /** So many notes of one video at most; the page says how many more there are. */
    private const int NOTES = 30;

    public function __construct(private readonly VideoPublishers $publishers, private readonly DoctorIdentityCheck $identity) {}

    /** @return array<string, mixed> */
    public function props(Request $request, User $staff): array
    {
        $open = fn ($query) => $query->where('status', 'open');
        $page = ListQuery::from($request)->defaultSort('created_at')->pages(HealthVideo::query()->whereHas('reports', $open)
            ->withExists(['reports as is_urgent' => fn ($query) => $query->where('status', 'open')->whereIn('reason', ReportVideo::URGENT)])
            ->withMin(['reports as first_reported_at' => $open], 'created_at')
            ->orderByDesc('is_urgent')->orderBy('first_reported_at'));
        $doctors = $this->publishers->doctors($page->data);
        /** @var Collection<string, Collection<int, HealthVideoReport>> $reports */
        $reports = HealthVideoReport::query()->select(['id', 'video_id', 'reason', 'created_at'])->selectRaw('note IS NOT NULL AS has_note')
            ->whereIn('video_id', array_column($page->data, 'id'))->where('status', 'open')->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('video_id');

        return [
            'videos' => $page->through(fn (HealthVideo $video): array => $this->row($video, $reports->get($video->id, new Collection), $staff, $doctors))->toArray(),
            'maxNoteLength' => 500,
        ];
    }

    /**
     * @param  Collection<int, HealthVideoReport>  $reports  newest first
     * @param  array<string, VideoDoctor>  $doctors
     * @return array<string, mixed>
     */
    private function row(HealthVideo $video, Collection $reports, User $staff, array $doctors): array
    {
        $isOwn = $video->doctor_id !== null && $this->identity->isSelf($staff, $video->doctor_id);
        $answers = ! $isOwn && $staff->can('moderate', $video);
        $noted = $reports->filter(fn (HealthVideoReport $report): bool => (bool) $report->getAttribute('has_note'));

        return [
            ...LibraryPages::other($video),
            'state' => $video->status,
            'publisher' => VideoPublishers::line($video, $doctors),
            'isOwn' => $isOwn,
            // One person has one open report about a video.
            'people' => $isOwn ? null : $reports->count(),
            'reasons' => $isOwn ? [] : self::reasons($reports),
            'isUrgent' => ! $isOwn && $video->getAttribute('is_urgent') === true,
            'firstAt' => $isOwn ? null : $reports->last()?->created_at->toIso8601ZuluString(),
            'notes' => $answers ? self::notes($noted->take(self::NOTES)) : null,
            'moreNotes' => $answers ? max(0, $noted->count() - self::NOTES) : 0,
            'answer' => $answers ? VideoSide::Company->to($video->id, 'reports/answer') : null,
            'version' => $answers ? AnswerReports::version($video, $reports->pluck('id')->all()) : null,
            'canComeOff' => $answers && $video->status === 'published',
            'canMarkPerson' => $answers && ($video->status === 'published' || ShownPerson::mayBeSaidOf($video)),
        ];
    }

    /**
     * @param  Collection<int, HealthVideoReport>  $reports
     * @return list<array{reason: string, count: int}>
     */
    private static function reasons(Collection $reports): array
    {
        $counts = $reports->countBy('reason');

        return array_values(array_map(fn (string $reason): array => ['reason' => $reason, 'count' => (int) $counts->get($reason)],
            array_filter(ReportVideo::REASONS, fn (string $reason): bool => $counts->has($reason))));
    }

    /**
     * @param  Collection<int, HealthVideoReport>  $noted
     * @return list<array{reason: string, note: string, at: string}>
     */
    private static function notes(Collection $noted): array
    {
        $texts = HealthVideoReport::query()->whereIn('id', $noted->pluck('id'))->pluck('note', 'id');

        return array_values($noted->map(fn (HealthVideoReport $report): array => [
            'reason' => $report->reason, 'note' => (string) $texts->get($report->id), 'at' => $report->created_at->toIso8601ZuluString(),
        ])->all());
    }
}
