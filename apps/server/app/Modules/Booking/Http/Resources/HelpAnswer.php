<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Resources;

use App\Modules\Support\Actions\EmergencyHelp;

/** 999, the helplines and the hospitals as the API gives them (schema EmergencyHelp). */
final class HelpAnswer
{
    public function __construct(private readonly EmergencyHelp $help) {}

    /**
     * @return array{
     *     number: string,
     *     helplines: list<array{name_bn: string, name_en: string, number: string, available: string|null}>,
     *     hospitals: list<array{name_bn: string, name_en: string, kind: string, phone: string|null, address: string|null, has_emergency: bool, lat: string|null, lng: string|null}>
     * }
     */
    public function of(?string $upazilaId = null): array
    {
        $help = $this->help->handle($upazilaId);

        return [
            'number' => $help['number'],
            'helplines' => array_map(fn (array $line): array => [
                'name_bn' => $line['nameBn'], 'name_en' => $line['nameEn'], 'number' => $line['number'], 'available' => $line['available'],
            ], $help['helplines']),
            'hospitals' => array_map(fn (array $one): array => [
                'name_bn' => $one['nameBn'], 'name_en' => $one['nameEn'], 'kind' => $one['kind'], 'phone' => $one['phone'],
                'address' => $one['address'], 'has_emergency' => $one['hasEmergency'], 'lat' => $one['lat'], 'lng' => $one['lng'],
            ], $help['hospitals']),
        ];
    }
}
