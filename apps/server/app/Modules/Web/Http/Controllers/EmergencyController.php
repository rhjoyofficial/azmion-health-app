<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Areas\AreaNode;
use App\Core\Areas\AreaTree;
use App\Core\Ui\Words;
use App\Modules\Support\Actions\EmergencyHelp;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteAlternates;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/emergency (site.emergency; WB-11, plan-WP-15 decision 33): 999 first, which stands in the page itself, then the helplines
 * and the hospitals of one upazila. No login; the place is only in the address, and an unknown one is no place.
 */
final class EmergencyController
{
    public function __invoke(Request $request, string $locale, EmergencyHelp $help, AreaTree $areas, SiteProps $props): Response
    {
        $upazila = $request->query('upazila');
        $place = is_string($upazila) ? $areas->findUpazila(strtolower($upazila)) : null;
        $asked = $place?->district->id ?? $request->query('district');
        $districts = array_merge(...array_map(fn (AreaNode $division): array => $division->children, $areas->tree()));
        $district = array_find($districts, fn (AreaNode $one): bool => $one->id === $asked);
        $found = $help->handle($place?->upazila->id);
        $name = $locale === 'bn' ? 'nameBn' : 'nameEn';
        $choices = fn (array $nodes): array => array_map(fn (AreaNode $one): array => ['id' => $one->id, 'name' => $one->name($locale)], $nodes);

        return Inertia::render('website/emergency', [
            ...$props->page($request, new Seo(
                title: Words::get('site.emergency.title'),
                description: Words::get('site.emergency.lead'),
                canonical: SiteUrl::path('site.emergency', $locale),
                alternates: SiteAlternates::of('site.emergency'),
                mayBeIndexed: $request->query->count() === 0,
            )),
            'helplines' => array_map(fn (array $line): array => ['name' => $line[$name], 'number' => $line['number'], 'available' => $line['available']], $found['helplines']),
            // Null: no place was chosen yet.
            'hospitals' => $place === null ? null : array_map(fn (array $one): array => [
                'name' => $one[$name], 'kind' => $one['kind'], 'phone' => $one['phone'], 'address' => $one['address'], 'hasEmergency' => $one['hasEmergency'],
                'lat' => $one['lat'], 'lng' => $one['lng'],
            ], $found['hospitals']),
            'districts' => $choices($districts),
            'upazilas' => $choices($district === null ? [] : $district->children),
            'district' => $district?->id,
            'upazila' => $place?->upazila->id,
        ]);
    }
}
