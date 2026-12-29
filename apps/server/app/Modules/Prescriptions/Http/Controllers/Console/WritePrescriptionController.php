<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Console;

use App\Core\Http\ETag;
use App\Modules\Prescriptions\Actions\Drafts\AddAllergyFromConsult;
use App\Modules\Prescriptions\Actions\Drafts\PreviewPrescription;
use App\Modules\Prescriptions\Actions\Drafts\SaveDraft;
use App\Modules\Prescriptions\Actions\Drafts\ShowDraft;
use App\Modules\Prescriptions\Http\Requests\SaveDraftRequest;
use App\Modules\Prescriptions\Http\Support\RxAddresses;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Http\Support\WordsJson;
use App\Modules\Prescriptions\Support\DraftJson;
use App\Modules\Prescriptions\Support\RxAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The writing page of a consult and what it sends while the doctor writes (plan-WP-17, routes). The page is Inertia, the rest is JSON. */
final class WritePrescriptionController
{
    public function show(Request $request, string $consult, ShowDraft $show, RxAccess $access, RxAddresses $addresses): Response|JsonResponse|RedirectResponse
    {
        $doctor = SignedInUser::of($request);
        $late = $access->paperAfterTheDays($doctor, strtolower($consult));
        if ($late !== null) {
            return new RedirectResponse(route('console.prescriptions.own', ['prescription' => $late], false));
        }
        $page = $show->handle($doctor, strtolower($consult), app()->getLocale());
        $page = [...$page, ...$addresses->page($doctor, $access->ownConsult($doctor, strtolower($consult)))];
        foreach (['draft', 'signed'] as $part) {
            if ($page[$part] !== null) {
                $page[$part]['actions'] = RxAddresses::of($page[$part]['prescriptionId']);
            }
        }

        // After an answer that got lost the page asks for the same data, until it knows (decision 25).
        return $request->wantsJson() && ! $request->hasHeader('X-Inertia') ? new JsonResponse($page) : Inertia::render('console/consults/prescription', $page);
    }

    public function save(SaveDraftRequest $request, string $consult, SaveDraft $save): JsonResponse
    {
        $saved = $save->handle(SignedInUser::of($request), strtolower($consult), $request->draft(), ETag::sent($request));

        return new JsonResponse([...DraftJson::of($saved, app()->getLocale()), 'actions' => RxAddresses::of($saved->prescription->id)]);
    }

    public function preview(Request $request, string $consult, PreviewPrescription $preview): JsonResponse
    {
        $ready = $preview->handle(SignedInUser::of($request), strtolower($consult), ETag::sent($request));

        return new JsonResponse([
            'wordsHash' => $ready->wordsHash,
            'missingFacts' => $ready->missingFacts,
            'check' => DraftJson::check($ready->result, $ready->answers, app()->getLocale()),
            'words' => WordsJson::of($ready->patient),
        ]);
    }

    public function allergy(Request $request, string $consult, AddAllergyFromConsult $add): JsonResponse
    {
        $words = $request->validate(['words' => ['required', 'string', 'max:120']])['words'];
        $row = $add->handle(SignedInUser::of($request), strtolower($consult), (string) $words);

        return new JsonResponse(['words' => $row->substance, 'saidBy' => $row->source], 201);
    }
}
