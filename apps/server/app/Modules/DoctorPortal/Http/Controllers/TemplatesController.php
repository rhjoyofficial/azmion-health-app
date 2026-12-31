<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Modules\DoctorPortal\Actions\Templates\KeepFavourite;
use App\Modules\DoctorPortal\Actions\Templates\ReadShelf;
use App\Modules\DoctorPortal\Actions\Templates\SaveTemplate;
use App\Modules\DoctorPortal\Actions\Templates\TakeTemplate;
use App\Modules\DoctorPortal\Http\Requests\FavouriteRequest;
use App\Modules\DoctorPortal\Http\Requests\TemplateRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The own templates and favourites: the page, and the answers the workspace asks for. */
final class TemplatesController
{
    public function index(Request $request, ReadShelf $read): Response
    {
        return Inertia::render('console/templates/index', ['shelf' => $read->handle(SignedInUser::of($request)), 'url' => '/console/templates', 'favouritesUrl' => '/console/favourites']);
    }

    public function mine(Request $request, ReadShelf $read): JsonResponse
    {
        return self::answer($read->handle(SignedInUser::of($request)));
    }

    public function store(TemplateRequest $request, SaveTemplate $save): JsonResponse
    {
        $id = $save->handle(SignedInUser::of($request), $request->string('kind')->toString(), trim($request->string('name')->toString()), $request->body(), $request->boolean('replaces'));

        return self::answer(['id' => $id], 201);
    }

    public function rename(Request $request, string $template, SaveTemplate $save): JsonResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:80']])['name'];
        $save->rename(SignedInUser::of($request), strtolower($template), trim((string) $name));

        return self::answer(['id' => strtolower($template)]);
    }

    public function take(Request $request, string $template, TakeTemplate $take): JsonResponse
    {
        return self::answer($take->handle(SignedInUser::of($request), strtolower($template)));
    }

    public function destroy(Request $request, string $template, SaveTemplate $save): JsonResponse
    {
        $save->delete(SignedInUser::of($request), strtolower($template));

        return self::answer(['id' => strtolower($template)]);
    }

    public function keep(FavouriteRequest $request, KeepFavourite $keep): JsonResponse
    {
        $medicine = strtolower($request->string('medicineId')->toString());
        $keep->handle(SignedInUser::of($request), $medicine, $request->dose());

        return self::answer(['medicineId' => $medicine]);
    }

    public function drop(Request $request, string $favourite, KeepFavourite $keep): JsonResponse
    {
        $keep->drop(SignedInUser::of($request), strtolower($favourite));

        return self::answer(['id' => strtolower($favourite)]);
    }

    /** @param  array<string, mixed>  $data */
    private static function answer(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private']);
    }
}
