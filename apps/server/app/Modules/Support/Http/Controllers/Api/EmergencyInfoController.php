<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Api;

use App\Modules\Support\Actions\EmergencyHelp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** GET /api/v1/emergency-info?upazila_id= (spec/05 M09, plan-WP-15 decision 33): made to be kept on the phone, a week when our server is away. */
final class EmergencyInfoController
{
    public function __invoke(Request $request, EmergencyHelp $help): JsonResponse
    {
        $request->validate(['upazila_id' => ['bail', 'sometimes', 'string', 'uuid']]);
        $upazila = $request->query('upazila_id');
        $found = $help->handle(is_string($upazila) ? strtolower($upazila) : null);
        $row = fn (array $one): array => array_combine(array_map(Str::snake(...), array_keys($one)), array_values($one));

        return new JsonResponse(['data' => [
            'number' => $found['number'], 'helplines' => array_map($row, $found['helplines']), 'hospitals' => array_map($row, $found['hospitals']),
        ]]);
    }
}
