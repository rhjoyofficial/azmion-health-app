<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Console;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Settings\SettingsService;
use App\Modules\Prescriptions\Actions\Drafts\ShowDraft;
use App\Modules\Prescriptions\Http\Support\RxAddresses;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Http\Support\WordsJson;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RxAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One paper of the doctor who signed it, also when the days of reading are over (plan-WP-17 decision 26): to stop it. Nothing else of the
 * patient stands here, no profile, no other paper, no fact.
 */
final class OwnPrescriptionController
{
    public function __invoke(Request $request, string $prescription, RxAccess $access, PrescriptionWords $words, AccessLogger $log, SettingsService $settings): Response
    {
        $own = $access->ownPrescription(SignedInUser::of($request), strtolower($prescription));
        $signed = ShowDraft::signed($own);
        abort_if($signed === null, 404);
        $log->log($own->person_id, $own, AccessBasis::Consult);

        return Inertia::render('console/consults/own-paper', [
            'signed' => [...$signed, 'actions' => RxAddresses::of($own->id, mayRead: false)],
            'words' => WordsJson::of($words->readPatient((string) $own->currentVersion?->patient_words_enc)),
            'reasonMinChars' => $settings->int('rx.amend_reason_min_chars'),
        ]);
    }
}
