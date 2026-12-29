<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Chat\OwnSupport;
use App\Modules\Support\Actions\Complaints\AcceptAnswer;
use App\Modules\Support\Actions\Complaints\ComplaintVisits;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use App\Modules\Support\Actions\Complaints\OwnComplaints;
use App\Modules\Support\Actions\Complaints\ReopenComplaint;
use App\Modules\Support\Actions\Complaints\WriteToComplaint;
use App\Modules\Support\Http\Requests\FileComplaintRequest;
use App\Modules\Support\Http\Requests\WriteToSupportRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The complaints of the login itself, for patients and for doctors (PA-101, plan-WP-15 decisions 21, 26 and 27; types/complaint-pages.d.ts). */
final class ComplaintController
{
    public function index(Request $request, #[CurrentUser] User $reader, OwnComplaints $complaints, ComplaintVisits $visits, OwnSupport $support): Response
    {
        $base = self::base($request);

        return AuthPages::render('shared/complaints/'.self::frame($request).'-list', [
            'list' => $complaints->list($reader, $request, $base)->toArray(),
            'topics' => FileComplaintRequest::TOPICS,
            'visits' => $visits->choices($reader),
            ...$support->notAnEmergencyService(),
            'fileUrl' => $base,
        ]);
    }

    public function show(Request $request, string $complaint, #[CurrentUser] User $reader, OwnComplaints $complaints, OwnSupport $support): Response
    {
        $url = self::base($request).'/'.strtolower($complaint);

        return AuthPages::render('shared/complaints/'.self::frame($request).'-one', [
            'complaint' => $complaints->show($reader, strtolower($complaint)),
            ...$support->notAnEmergencyService(),
            'urls' => ['write' => "{$url}/messages", 'accept' => "{$url}/accept", 'reopen' => "{$url}/reopen"],
            'listUrl' => self::base($request),
        ]);
    }

    public function file(FileComplaintRequest $request, #[CurrentUser] User $filer, FileComplaint $file): RedirectResponse
    {
        $complaint = $file->handle($filer, $request->topic(), $request->body(), $request->isClinical(), $request->visit());

        return self::to($request, $complaint->id, $complaint->urgent_at !== null, 'filed');
    }

    public function write(WriteToSupportRequest $request, string $complaint, #[CurrentUser] User $writer, WriteToComplaint $write): RedirectResponse
    {
        return self::to($request, $complaint, $write->handle($writer, strtolower($complaint), $request->body()), 'written');
    }

    public function accept(Request $request, string $complaint, #[CurrentUser] User $person, AcceptAnswer $accept): RedirectResponse
    {
        $accept->handle($person, strtolower($complaint));

        return self::to($request, $complaint, false, 'accepted');
    }

    public function reopen(WriteToSupportRequest $request, string $complaint, #[CurrentUser] User $person, ReopenComplaint $reopen): RedirectResponse
    {
        return self::to($request, $complaint, $reopen->handle($person, strtolower($complaint), $request->body()), 'reopened');
    }

    /** With a danger word the red block speaks alone, as in the chat. */
    private static function to(Request $request, string $complaint, bool $isDanger, string $toast): RedirectResponse
    {
        if (! $isDanger) {
            Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("complaints.toast.{$toast}")]);
        }

        return redirect()->to(PublicUrl::to(self::base($request).'/'.strtolower($complaint)), 303);
    }

    private static function base(Request $request): string
    {
        return $request->segment(1) === 'console' ? '/console/complaints' : '/app/complaints';
    }

    /** @return 'console'|'patient' the page file, so that each website loads its own frame and words */
    private static function frame(Request $request): string
    {
        return $request->segment(1) === 'console' ? 'console' : 'patient';
    }
}
