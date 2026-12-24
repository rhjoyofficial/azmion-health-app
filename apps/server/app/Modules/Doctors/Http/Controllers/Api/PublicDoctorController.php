<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Api;

use App\Core\Http\Paginated;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Modules\Doctors\Actions\Catalogue\ListPublicSpecialities;
use App\Modules\Doctors\Http\Requests\Catalogue\PublicDoctorsRequest;
use App\Modules\Doctors\Http\Resources\Catalogue\PublicDoctor;
use App\Modules\Doctors\Support\DoctorDirectoryQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use stdClass;

/** The public reads GET /api/v1/specialities, /doctors and /doctors/{id} (plan-WP-11 decision 48). A guest may ask. */
final class PublicDoctorController
{
    public function specialities(ListPublicSpecialities $list): JsonResponse
    {
        return new JsonResponse(['data' => $list->handle()]);
    }

    /** @return Paginated<array<string, mixed>> */
    public function index(Request $request, Clock $clock, DoctorDirectoryQuery $doctors): Paginated
    {
        $ask = PublicDoctorsRequest::from($request, $clock);
        $page = $doctors->page($ask->filters, $ask->cursor, $ask->limit, $ask->sort, $ask->mode);
        $details = $doctors->details($page['rows']);
        $free = $doctors->nextFreeByMode($page['rows']);
        $link = fn (?string $cursor): ?string => $cursor === null ? null : PublicUrl::to('/api/v1/doctors').'?'.Arr::query([...$request->query(), 'cursor' => $cursor]);

        return new Paginated(
            array_map(fn (stdClass $row): array => PublicDoctor::card($row, $details, $free), $page['rows']),
            ['limit' => $ask->limit, 'has_more' => $page['next'] !== null, 'next_cursor' => $page['next'], 'prev_cursor' => $page['prev']],
            ['next' => $link($page['next']), 'prev' => $link($page['prev'])],
        );
    }

    /** 404 for everybody who is not listed, whatever the reason. */
    public function show(string $id, DoctorDirectoryQuery $doctors): JsonResponse
    {
        $row = $doctors->one($id) ?? abort(404);

        return new JsonResponse(['data' => PublicDoctor::profile($row, $doctors->details([$row]), $doctors->nextFreeByMode([$row]), $doctors->feesOf($row->id))]);
    }
}
