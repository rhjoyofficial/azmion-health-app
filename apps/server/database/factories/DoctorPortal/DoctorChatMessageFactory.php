<?php

declare(strict_types=1);

namespace Database\Factories\DoctorPortal;

use App\Core\Database\Casts\Bytea;
use App\Modules\Accounts\Models\Person;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: the patient's first message on a new chat, text only.
 *
 * @extends Factory<DoctorChatMessage>
 */
final class DoctorChatMessageFactory extends Factory
{
    protected $model = DoctorChatMessage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'chat_id' => DoctorChat::factory(),
            'sender_side' => 'patient',
            'sender_user_id' => fn (array $attributes) => Person::query()
                ->whereKey(DoctorChat::query()->whereKey($attributes['chat_id'])->value('person_id'))
                ->value('user_id'),
            'doctor_name_snapshot' => null,
            'bmdc_snapshot' => null,
            'body_enc' => 'My report came back, is the sugar value fine?',
            'file_id' => null,
            'sent_at' => CarbonImmutable::now(),
        ];
    }

    /** A doctor's reply in the doctor's own name and BMDC number (BMDC 7.4). */
    public function fromDoctor(?Doctor $doctor = null): static
    {
        return $this->state(function (array $attributes) use ($doctor): array {
            $doctor ??= Doctor::factory()->create();

            return [
                'sender_side' => 'doctor',
                'sender_user_id' => $doctor->user_id,
                'doctor_name_snapshot' => $doctor->full_name,
                'bmdc_snapshot' => $doctor->bmdc_number,
                'body_enc' => 'The value is in the normal range.',
            ];
        });
    }

    /** A photo of a report attached, no text. */
    public function withFile(): static
    {
        return $this->state(fn (array $attributes) => ['body_enc' => null, 'file_id' => self::sampleFileId()]);
    }

    /** A files row for a sample photo (no object in storage). */
    public static function sampleFileId(): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id,
            'bucket' => 'staging',
            'object_key' => 'sample/doctor-chat/'.$id.'.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 40960,
            'sha256' => Bytea::literal(random_bytes(32)),
            'encryption' => 'bucket',
        ]);

        return $id;
    }
}
