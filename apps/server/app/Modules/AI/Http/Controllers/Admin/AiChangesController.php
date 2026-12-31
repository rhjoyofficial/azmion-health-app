<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\AI\Actions\Changes\ShowChanges;
use App\Modules\AI\Actions\ShowAidsForOffice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** The medical lead and the AI (plan-WP-20, routes of 20b): what doctors change in numbers, and the drafts of one consult with a reason. */
final class AiChangesController
{
    public function index(Request $request, #[CurrentUser] User $lead, ShowChanges $show): Response
    {
        $month = $request->query('month');
        $after = $request->query('after');

        return Inertia::render('admin/ai/changes', $show->handle($lead, is_string($month) ? $month : null, is_string($after) && Str::isUuid($after) ? $after : null));
    }

    /** The page asks for the reason and holds nothing of the consult. */
    public function ask(string $consult): Response
    {
        return Inertia::render('admin/ai/consult', ['openUrl' => "/admin/consults/{$consult}/ai", 'reasonMinChars' => ShowAidsForOffice::REASON_LETTERS]);
    }

    /** A POST, although it only reads: the reason may name an illness, and an address is written down in many places. */
    public function open(Request $request, string $consult, #[CurrentUser] User $lead, ShowAidsForOffice $show): JsonResponse
    {
        $reason = $request->validate(['reason' => ['bail', 'required', 'string', 'min:'.ShowAidsForOffice::REASON_LETTERS, 'max:500']])['reason'];

        return new JsonResponse($show->handle($lead, strtolower($consult), $reason, ListQuery::from($request)), 200, ['Cache-Control' => 'no-store, private']);
    }
}
