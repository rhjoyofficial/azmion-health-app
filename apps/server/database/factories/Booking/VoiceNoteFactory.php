<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Core\Database\Casts\Bytea;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\VoiceNote;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: a 30 second voice note on a new booking. The file row is written straight to `files`: the Core FileStore
 * owns real uploads, and a schema test needs only the row, not an object in storage.
 *
 * @extends Factory<VoiceNote>
 */
final class VoiceNoteFactory extends Factory
{
    protected $model = VoiceNote::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'file_id' => fn (): string => self::sampleFileId(),
            'duration_s' => 30,
            'summary_draft_id' => null,
        ];
    }

    /** A files row for a sample voice recording (no object in storage). */
    public static function sampleFileId(): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id,
            'bucket' => 'clinical-docs',
            'object_key' => 'sample/voice-notes/'.$id.'.ogg',
            'mime' => 'audio/ogg',
            'size_bytes' => 48000,
            'sha256' => Bytea::literal(random_bytes(32)),
            'encryption' => 'bucket',
        ]);

        return $id;
    }
}
