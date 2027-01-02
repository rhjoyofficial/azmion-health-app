<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: a lab report the patient uploaded from their own login, active in the vault, with its file.
 * The file row is written straight to `files`: the Core FileStore owns real uploads, and a schema test needs only
 * the row. consult_id, prescription_version_id and service_order_id stay NULL (other groups, WP-05).
 *
 * @extends Factory<VaultItem>
 */
final class VaultItemFactory extends Factory
{
    protected $model = VaultItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'kind' => 'report',
            'title' => 'Blood test report',
            'source' => 'upload',
            'file_id' => fn (): string => self::sampleFileId(),
            'consult_id' => null,
            'prescription_version_id' => null,
            'service_order_id' => null,
            'occurred_on' => fake()->dateTimeBetween('-1 year')->format('Y-m-d'),
            'uploaded_by' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id')
                ?? User::factory(),
            'status' => 'active',
            'deleted_at' => null,
        ];
    }

    /** Removed by the user: status and time set together. */
    public function deleted(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'deleted', 'deleted_at' => now()]);
    }

    /** A files row for a sample vault document (no object in storage). */
    public static function sampleFileId(): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id,
            'bucket' => 'vault',
            'object_key' => 'sample/vault/'.$id.'.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 900000,
            'sha256' => Bytea::literal(random_bytes(32)),
            'encryption' => 'bucket',
        ]);

        return $id;
    }
}
