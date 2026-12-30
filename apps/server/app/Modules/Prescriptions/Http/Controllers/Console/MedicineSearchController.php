<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Console;

use App\Modules\Prescriptions\Actions\Medicines\SearchMedicines;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The search beside the draft. Limited per account, 20 rows, and nobody learns from it what a patient takes. */
final class MedicineSearchController
{
    public function __invoke(Request $request, SearchMedicines $search): JsonResponse
    {
        $words = $request->validate(['q' => ['required', 'string', 'min:'.SearchMedicines::MIN_LETTERS, 'max:60']])['q'];

        return new JsonResponse($search->handle((string) $words));
    }
}
