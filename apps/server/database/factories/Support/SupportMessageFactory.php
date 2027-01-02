<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Core\Database\Casts\Bytea;
use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Models\SupportThread;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: a text message from the user who opened a new thread, no file.
 *
 * @extends Factory<SupportMessage>
 */
final class SupportMessageFactory extends Factory
{
    protected $model = SupportMessage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'thread_id' => SupportThread::factory(),
            'sender_user_id' => fn (array $attributes) => SupportThread::query()->whereKey($attributes['thread_id'])->value('user_id'),
            'sender_side' => 'user',
            'body_enc' => 'Hello, I need help with my booking.',
            'file_id' => null,
            'sent_at' => CarbonImmutable::now(),
        ];
    }

    /** A screenshot attached, no text. */
    public function withFile(): static
    {
        return $this->state(fn (array $attributes) => ['body_enc' => null, 'file_id' => self::sampleFileId()]);
    }

    /** A files row for a sample screenshot (no object in storage). */
    public static function sampleFileId(): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id,
            'bucket' => 'staging',
            'object_key' => 'sample/support/'.$id.'.png',
            'mime' => 'image/png',
            'size_bytes' => 20480,
            'sha256' => Bytea::literal(random_bytes(32)),
            'encryption' => 'bucket',
        ]);

        return $id;
    }
}
