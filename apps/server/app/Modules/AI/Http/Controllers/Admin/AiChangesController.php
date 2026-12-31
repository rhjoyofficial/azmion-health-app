<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\AI\Actions\Changes\ShowChanges;
use App\Modules\AI\Actions\ShowAidsForOffice;
use App\Modules\Calls\Enums\CaseKind;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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

    /** The page asks for the reason and holds nothing of the consult. The page of a case names itself in the address, by its id alone. */
    public function ask(Request $request, string $consult): Response
    {
        $case = CaseKind::tryFrom((string) $request->string('case'));
        $caseId = (string) $request->string('case_id');

        return Inertia::render('admin/ai/consult', [
            'openUrl' => "/admin/consults/{$consult}/ai", 'reasonMinChars' => ShowAidsForOffice::REASON_LETTERS,
            'case' => $case !== null && Str::isUuid($caseId) ? ['kind' => $case->value, 'id' => $caseId] : null,
        ]);
    }

    /** A POST, although it only reads: the reason may name an illness, and an address is written down in many places. */
    public function open(Request $request, string $consult, #[CurrentUser] User $lead, ShowAidsForOffice $show): JsonResponse
    {
        $asked = $request->validate([
            'reason' => ['bail', 'required', 'string', 'min:'.ShowAidsForOffice::REASON_LETTERS, 'max:500'],
            'case' => ['bail', 'nullable', 'required_with:case_id', 'string', Rule::enum(CaseKind::class)],
            'case_id' => ['bail', 'nullable', 'required_with:case', 'uuid'],
        ]);
        $case = isset($asked['case']) ? CaseKind::from($asked['case']) : null;

        return new JsonResponse($show->handle($lead, strtolower($consult), $asked['reason'], $case, $asked['case_id'] ?? '', ListQuery::from($request)), 200, ['Cache-Control' => 'no-store, private']);
    }
}
