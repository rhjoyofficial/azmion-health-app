<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Console;

use App\Modules\Prescriptions\Actions\Drafts\AddAllergyFromConsult;
use App\Modules\Prescriptions\Actions\Drafts\PreviewPrescription;
use App\Modules\Prescriptions\Actions\Drafts\SaveDraft;
use App\Modules\Prescriptions\Actions\Drafts\ShowDraft;
use App\Modules\Prescriptions\Http\Requests\SaveDraftRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Support\DosePlan;
use App\Modules\Prescriptions\Support\DraftJson;
use App\Modules\Prescriptions\Support\Words\WordsLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use App\Core\Http\ETag;

/** The writing page of a consult and what it sends while the doctor writes (plan-WP-17, routes). The page is Inertia, the rest is JSON. */
final class WritePrescriptionController
{
    public function show(Request $request, string $consult, ShowDraft $show): Response|JsonResponse
    {
        $page = $show->handle(SignedInUser::of($request), strtolower($consult), app()->getLocale());

        // After an answer that got lost the page asks for the same data, until it knows (decision 25).
        return $request->wantsJson() && ! $request->hasHeader('X-Inertia') ? new JsonResponse($page) : Inertia::render('console/consults/prescription', $page);
    }

    public function save(SaveDraftRequest $request, string $consult, SaveDraft $save): JsonResponse
    {
        $saved = $save->handle(SignedInUser::of($request), strtolower($consult), $request->draft(), ETag::sent($request));

        return new JsonResponse(DraftJson::of($saved, app()->getLocale()));
    }

    public function preview(Request $request, string $consult, PreviewPrescription $preview): JsonResponse
    {
        $ready = $preview->handle(SignedInUser::of($request), strtolower($consult), ETag::sent($request));
        $words = $ready->patient;

        return new JsonResponse([
            'wordsHash' => $ready->wordsHash,
            'missingFacts' => $ready->missingFacts,
            'check' => DraftJson::check($ready->result, $ready->answers, app()->getLocale()),
            'words' => [
                'number' => $words->number, 'version' => $words->version, 'date' => $words->date, 'label' => $words->label,
                'patient' => ['name' => $words->patientName, 'age' => $words->age, 'sex' => $words->sex, 'weightKg' => $words->weightKg],
                'doctor' => ['nameBn' => $words->doctorNameBn, 'nameEn' => $words->doctorNameEn, 'degrees' => $words->doctorDegrees, 'bmdcNumber' => $words->bmdcNumber],
                'diagnosis' => $words->diagnosis,
                'lines' => array_map(self::line(...), $words->lines),
                'tests' => $words->tests, 'adviceBn' => $words->adviceBn, 'adviceEn' => $words->adviceEn, 'followUpOn' => $words->followUpOn,
            ],
        ]);
    }

    /** @return array<string, mixed> RxWordsLine */
    private static function line(WordsLine $line): array
    {
        return [
            'name' => $line->name, 'contents' => $line->contents, 'strength' => $line->strength, 'route' => $line->route, 'typed' => $line->typedByDoctor,
            'continues' => $line->continues, 'pictures' => (new DosePlan)->pictures($line->dose), 'sentenceBn' => $line->sentenceBn, 'sentenceEn' => $line->sentenceEn,
            'ownWords' => $line->ownWords,
        ];
    }

    public function allergy(Request $request, string $consult, AddAllergyFromConsult $add): JsonResponse
    {
        $words = $request->validate(['words' => ['required', 'string', 'max:120']])['words'];
        $row = $add->handle(SignedInUser::of($request), strtolower($consult), (string) $words);

        return new JsonResponse(['words' => $row->substance, 'saidBy' => $row->source], 201);
    }
}
