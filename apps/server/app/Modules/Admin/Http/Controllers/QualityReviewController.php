<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\Quality\FinishReview;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Support\MedicalLeads;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\AI\Contracts\AidsOfCase;
use App\Modules\Booking\Actions\Intake\ReadFormWithReason;
use App\Modules\Calls\Contracts\OwnConsults;
use App\Modules\Calls\Enums\CaseKind;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The quality review of a medical lead (FR-ADM-06, plan-WP-16 decision 38): the own ones, one page each with the film and the questions. */
final class QualityReviewController
{
    private const string LIST = '/admin/quality-reviews';

    public function index(Request $request): Response
    {
        $page = ListQuery::from($request)->filters(['status' => 'status'])->defaultSort('-assigned_at')->pages(QualityReview::query()->where('reviewer_id', self::actor($request)->id));
        $consults = $this->consults(array_map(static fn (QualityReview $one): string => $one->consult_id, $page->data));

        return Inertia::render('admin/quality-reviews/index', [
            'reviews' => $page->through(static fn (QualityReview $one): array => [
                'reviewId' => $one->id,
                'day' => $one->sample_batch,
                'doctor' => $consults[$one->consult_id]['doctor'] ?? '',
                'status' => $one->status,
                'points' => $one->total_score,
                'url' => PublicUrl::to(self::LIST."/{$one->id}"),
            ])->toArray(),
            // Without a medical lead the days wait; then nobody opens this page, so it is said to the admin on the health page too.
            'hasLeads' => MedicalLeads::all() !== [],
            'withoutLead' => QualityReview::query()->where('status', 'assigned')->whereNull('reviewer_id')->count(),
        ]);
    }

    public function show(Request $request, string $review, OwnConsults $own, AidsOfCase $aids, ReadFormWithReason $forms): Response
    {
        $one = QualityReview::query()->whereKey($review)->where('reviewer_id', self::actor($request)->id)->firstOrFail();
        $consult = $this->consults([$one->consult_id])[$one->consult_id];
        // Whoever has come to a side of this call judges it no more; the night gives it to another one.
        $isShut = $one->status === 'done' || $own->isOwn(self::actor($request), $one->consult_id);

        return Inertia::render('admin/quality-reviews/show', [
            'reviewId' => $one->id,
            'day' => $one->sample_batch,
            'doctor' => $consult['doctor'],
            'startedAt' => $consult['startedAt'],
            'questions' => $one->criteria,
            'answers' => $one->scores,
            'points' => $one->total_score,
            'remark' => $one->comments_enc,
            'isDone' => $one->status === 'done',
            'form' => $isShut ? null : $forms->doorForLead(self::actor($request), $consult['bookingId']),
            'urls' => [
                'save' => $isShut ? null : PublicUrl::to(self::LIST."/{$one->id}"),
                'open' => $isShut || $consult['recordingId'] === null ? null : PublicUrl::to("/admin/recordings/{$consult['recordingId']}/open"),
                'close' => $consult['recordingId'] === null ? null : PublicUrl::to("/admin/recordings/{$consult['recordingId']}/close"),
                'aids' => $aids->linkFor(self::actor($request), CaseKind::QualitySample, $one->id, $one->consult_id),
                'list' => PublicUrl::to(self::LIST),
            ],
        ]);
    }

    public function store(Request $request, string $review, FinishReview $finish): RedirectResponse
    {
        $asked = $request->validate([
            'answers' => ['bail', 'required', 'array', 'max:20'],
            'answers.*' => ['bail', 'required', 'string', 'in:'.implode(',', array_keys(FinishReview::ANSWERS))],
            'remark' => ['bail', 'nullable', 'string', 'max:2000'],
        ]);
        /** @var array<string, string> $answers */
        $answers = $asked['answers'];
        try {
            $finish->handle(self::actor($request), $review, $answers, $asked['remark'] ?? null);
            $toast = ['type' => 'success', 'message' => Words::get('recording_office.reviews.saved')];
        } catch (ReviewRefused $refused) {
            if ($refused->problem !== 'own_review' || ! $request->hasHeader('X-Inertia')) {
                throw $refused;
            }
            // Its page is not theirs any more, so the word stands on the list.
            $toast = ['type' => 'error', 'message' => Words::get('recording_office.error.own_review')];
        }
        Inertia::flash('toast', $toast);

        return new RedirectResponse(PublicUrl::to(self::LIST), 303);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{bookingId: string, doctor: string, startedAt: string|null, recordingId: string|null}>
     */
    private function consults(array $ids): array
    {
        return DB::table('consults as c')->leftJoin('doctors as d', 'd.id', '=', 'c.doctor_id')->leftJoin('recordings as r', 'r.consult_id', '=', 'c.id')->whereIn('c.id', $ids)
            ->get(['c.id', 'c.booking_id', 'c.started_at', 'd.full_name', 'r.id as recording_id'])
            ->mapWithKeys(static fn (object $row): array => [(string) $row->id => [
                'bookingId' => (string) $row->booking_id, 'doctor' => (string) $row->full_name, 'startedAt' => $row->started_at === null ? null : CarbonImmutable::parse($row->started_at)->toIso8601String(), 'recordingId' => $row->recording_id === null ? null : (string) $row->recording_id,
            ]])->all();
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
