<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Modules\Calls\Actions\Numbers\KeepMinute;
use App\Modules\Calls\Http\Requests\CallMinuteRequest;
use App\Modules\Calls\Http\Support\CallRequest;
use Illuminate\Http\Response;

/** The numbers of the own line, once a minute (plan-WP-16 decision 20). */
final class NumbersController
{
    public function __invoke(CallMinuteRequest $request, KeepMinute $keep): Response
    {
        $call = CallRequest::of($request);
        $keep->handle($call->user, $call->consult->id, $request->minute(), $request->numbers());

        return new Response(status: 204, headers: ['Cache-Control' => 'no-store, private']);
    }
}
