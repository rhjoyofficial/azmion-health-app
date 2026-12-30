<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Modules\DoctorPortal\Actions\History\ReadPatientHistory;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The part "patient" of the workspace. Nothing of it is kept in the browser. */
final class HistoryController
{
    public function __construct(private readonly ReadPatientHistory $history) {}

    public function show(Request $request, string $consult): JsonResponse
    {
        return self::answer($this->history->handle(SignedInUser::of($request), strtolower($consult), ListQuery::from($request)));
    }

    /** @param  'prescriptions'|'notes'|'papers'  $part  held by the route */
    public function more(Request $request, string $consult, string $part): JsonResponse
    {
        return self::answer($this->history->more(SignedInUser::of($request), strtolower($consult), $part, ListQuery::from($request)));
    }

    public function prescription(Request $request, string $consult, string $prescription): JsonResponse
    {
        return self::answer($this->history->prescription(SignedInUser::of($request), strtolower($consult), strtolower($prescription)));
    }

    public function paper(Request $request, string $consult, string $item): JsonResponse
    {
        return self::answer($this->history->paper(SignedInUser::of($request), strtolower($consult), strtolower($item)));
    }

    /** @param  array<string, mixed>  $data */
    private static function answer(array $data): JsonResponse
    {
        return new JsonResponse($data, 200, ['Cache-Control' => 'no-store, private']);
    }
}
