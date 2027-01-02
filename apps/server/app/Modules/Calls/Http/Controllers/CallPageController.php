<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Modules\Calls\Http\Support\CallPage;
use App\Modules\Calls\Http\Support\CallRequest;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The page of a call, before it, in it and after it. */
final class CallPageController
{
    /** The patient's side, and a guest who came with a code. */
    public function patient(Request $request, CallPage $page): Response
    {
        $call = CallRequest::of($request);

        return AuthPages::render('patient/calls/call', $page->of($call->user, $call->consult, $call->role, $call->doors));
    }

    /** A health worker with the patient beside them (plan-WP-24 decision 27). */
    public function helper(Request $request, CallPage $page): Response
    {
        $call = CallRequest::of($request);

        return AuthPages::render('admin/hw/call', $page->of($call->user, $call->consult, $call->role, $call->doors, $call->helpId));
    }

    /** The doctor: each opening stands in the access log, before anything is shown. */
    public function doctor(Request $request, CallPage $page, AccessLogger $access): Response
    {
        $call = CallRequest::of($request);
        $access->log($call->consult->person_id, $call->consult, AccessBasis::Consult);

        return Inertia::render('console/calls/call', $page->of($call->user, $call->consult, $call->role, $call->doors));
    }
}
