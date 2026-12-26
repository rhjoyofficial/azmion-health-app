<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Core\Areas\AreaNode;
use App\Core\Areas\AreaTree;
use App\Modules\Booking\Http\Requests\FreeSlotsRequest;
use App\Modules\Booking\Http\Resources\HelpAnswer;
use App\Modules\Booking\Http\Support\TimesOnOffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What anybody may read (plan-WP-12, API): the free times of a doctor, who to call, and the places to pick from. */
final class PublicBookingController
{
    /** An empty list for a doctor nobody can book, for an unknown one and for what is no id, all alike. */
    public function slots(FreeSlotsRequest $request, TimesOnOffer $times, string $id): JsonResponse
    {
        return new JsonResponse(['data' => array_map(
            fn (array $time): array => ['id' => $time['id'], 'starts_at' => $time['startsAt'], 'ends_at' => $time['endsAt'], 'modes' => $time['modes']],
            $times->of($id, $request->from(), $request->to(), $request->mode()),
        )]);
    }

    public function emergencyHelp(Request $request, HelpAnswer $help): JsonResponse
    {
        $request->validate(['upazila' => ['bail', 'sometimes', 'string', 'uuid']]);
        $upazila = $request->query('upazila');

        return new JsonResponse(['data' => $help->of(is_string($upazila) ? strtolower($upazila) : null)]);
    }

    /** Every upazila, served or not, and nothing here says which. */
    public function emergencyAreas(AreaTree $areas): JsonResponse
    {
        $row = fn (AreaNode $node): array => ['id' => $node->id, 'name_bn' => $node->nameBn, 'name_en' => $node->nameEn];
        $districts = array_merge(...array_map(fn (AreaNode $division): array => $division->children, $areas->tree()));

        return new JsonResponse(['data' => array_map(
            fn (AreaNode $district): array => [...$row($district), 'upazilas' => array_map($row, $district->children)], $districts)]);
    }
}
