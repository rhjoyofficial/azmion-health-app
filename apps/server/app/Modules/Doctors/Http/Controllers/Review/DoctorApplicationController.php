<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Review;

use App\Core\Http\ETag;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\SetApplicationRetention;
use App\Modules\Doctors\Actions\Review\StartReview;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Requests\Review\DecideApplicationRequest;
use App\Modules\Doctors\Http\Requests\Review\SetRetentionRequest;
use App\Modules\Doctors\Http\Support\Review\ApplicationPage;
use App\Modules\Doctors\Http\Support\Review\ApplicationQueue;
use App\Modules\Doctors\Http\Support\Review\ReviewAnswer;
use App\Modules\Doctors\Http\Support\Review\ReviewWords;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\CredentialChoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** AD-10 and AD-11: the applications, one application, and what a reviewer does with it (plan-WP-11 decisions 11, 20 to 22). */
final class DoctorApplicationController
{
    public function index(Request $request, ApplicationQueue $queue): Response
    {
        $tab = $request->query('tab', ApplicationQueue::APPLICATIONS);
        if (! in_array($tab, ApplicationQueue::TABS, true)) {
            throw new NotFoundHttpException;
        }

        return Inertia::render('admin/doctor-applications/index', [
            'tab' => $tab,
            'tabs' => $queue->tabs(),
            'applications' => $tab === ApplicationQueue::APPLICATIONS ? $queue->applications($request, ReviewAnswer::reader($request))->toArray() : null,
            'renewals' => $tab === ApplicationQueue::RENEWALS ? $queue->renewals($request)->toArray() : null,
            'profileChanges' => $tab === ApplicationQueue::PROFILE_CHANGES ? $queue->profileChanges($request)->toArray() : null,
            'documentsMissing' => $tab === ApplicationQueue::DOCUMENTS_MISSING ? $queue->documentsMissing($request)->toArray() : null,
            'filters' => ApplicationQueue::filters($request),
            'specialities' => ReviewWords::specialityChoices(),
        ]);
    }

    public function show(Request $request, string $doctor, ApplicationPage $page): Response
    {
        $version = (string) ETag::of('doctors', $doctor);
        // A draft was never sent: its page does not exist for a reviewer (R9, H2).
        $row = Doctor::query()->whereNull('erased_at')->where('status', '<>', DoctorStatus::Draft->value)->findOrFail($doctor);

        return Inertia::render('admin/doctor-applications/show', $page->props(ReviewAnswer::reader($request), $row, $version));
    }

    public function startReview(Request $request, string $doctor, StartReview $start): RedirectResponse
    {
        $start->handle(ReviewAnswer::reader($request), $doctor, ETag::sent($request));

        return ReviewAnswer::done("/admin/doctor-applications/{$doctor}", 'review_started');
    }

    public function decide(DecideApplicationRequest $request, string $doctor, DecideApplication $decide): RedirectResponse
    {
        /** @var list<array<string, mixed>> $typed */
        $typed = array_values((array) $request->validated('credentials'));
        $choices = [];
        foreach ($typed as $index => $choice) {
            $choices[strtolower((string) $choice['id'])] = CredentialChoice::from($choice, "credentials.{$index}");
        }
        /** @var list<string> $ticks */
        $ticks = array_values((array) $request->validated('checklist'));
        $status = $decide->handle(ReviewAnswer::reader($request), $doctor, (string) $request->validated('decision'), $ticks, $choices,
            $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctor-applications/{$doctor}", match ($status) {
            DoctorStatus::Approved->value => 'application_approved',
            DoctorStatus::Rejected->value => 'application_rejected',
            DoctorStatus::ChangesRequested->value => 'changes_requested',
            default => 'first_approval_kept',
        });
    }

    public function retention(SetRetentionRequest $request, string $doctor, SetApplicationRetention $set): RedirectResponse
    {
        $set->handle(ReviewAnswer::reader($request), $doctor, $request->text('reapply_allowed_from'), $request->text('erase_after'),
            (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctor-applications/{$doctor}", 'retention_saved');
    }
}
