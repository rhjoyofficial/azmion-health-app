<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Console;

use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Modules\AI\Actions\Drafts\DecideItem;
use App\Modules\AI\Actions\Drafts\ShowDrafts;
use App\Modules\AI\Actions\Drafts\WriteAgain;
use App\Modules\AI\Actions\Transcript\ShowTalk;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Work\ConsultDraftWork;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The AI in the workspace of a consult. HEALTH DATA: nothing of it is kept in the browser. */
final class WorkAiController
{
    public function show(Request $request, string $consult, ShowDrafts $show): JsonResponse
    {
        return self::answer($show->handle(SignedInUser::of($request), strtolower($consult)));
    }

    public function talk(Request $request, string $consult, ShowTalk $show): JsonResponse
    {
        return self::answer($show->handle(SignedInUser::of($request), strtolower($consult), ListQuery::from($request)));
    }

    public function decide(Request $request, string $consult, string $item, DecideItem $decide): JsonResponse
    {
        $request->validate(['decision' => ['present', 'nullable', 'string', Rule::in(DecideItem::DECISIONS)], 'version' => ['required', 'string', 'max:64']]);
        $decision = $request->input('decision');

        return self::answer($decide->handle(SignedInUser::of($request), strtolower($consult), strtolower($item), is_string($decision) ? $decision : null, ETag::sent($request)));
    }

    /** @param  string  $kind  the name of the draft, held by the route */
    public function again(Request $request, string $consult, string $kind, WriteAgain $again): JsonResponse
    {
        $wanted = array_find(AiKind::drafts(), static fn (AiKind $one): bool => ConsultDraftWork::draftKind($one) === $kind) ?? abort(404);
        $again->handle(SignedInUser::of($request), strtolower($consult), $wanted);

        return self::answer(['asked' => true], 202);
    }

    /** @param  array<string, mixed>  $data */
    private static function answer(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private']);
    }
}
