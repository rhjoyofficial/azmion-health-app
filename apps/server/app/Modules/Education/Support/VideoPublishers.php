<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Directory\VideoDoctor;
use App\Core\Directory\VideoDoctors;
use App\Modules\Education\Models\HealthVideo;

/** Who a video is by, as the pages of the staff name it: the company, or the doctor as the public page does. */
final class VideoPublishers
{
    public function __construct(private readonly VideoDoctors $doctors) {}

    /**
     * @param  list<HealthVideo>  $videos
     * @return array<string, VideoDoctor> by doctor id
     */
    public function doctors(array $videos): array
    {
        return $this->doctors->named(array_values(array_unique(array_filter(array_column($videos, 'doctor_id')))), app()->getLocale());
    }

    /**
     * @param  array<string, VideoDoctor>  $doctors  of doctors()
     * @return array{kind: 'company'}|array{kind: 'doctor', title: string|null, name: string, bmdcNumber: string, isListed: bool}
     */
    public static function line(HealthVideo $video, array $doctors): array
    {
        if ($video->doctor_id === null) {
            return ['kind' => 'company'];
        }
        $doctor = $doctors[$video->doctor_id] ?? null;

        return [
            'kind' => 'doctor', 'title' => $doctor?->title, 'name' => $doctor->name ?? '', 'bmdcNumber' => $doctor->bmdcNumber ?? '',
            'isListed' => $doctor->isListed ?? false,
        ];
    }
}
