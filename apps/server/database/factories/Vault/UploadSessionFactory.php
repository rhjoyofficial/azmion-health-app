<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\UploadSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: one 4 MB photo just received from the patient's own login, to be reduced to 1 MB, expiring in 24 hours.
 *
 * @extends Factory<UploadSession>
 */
final class UploadSessionFactory extends Factory
{
    protected $model = UploadSession::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'user_id' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id')
                ?? User::factory(),
            'original_size_bytes' => 4_000_000,
            'reduced_file_id' => null,
            'target_bytes' => 1_000_000,
            'page_count' => 1,
            'from_pdf' => false,
            'original_file_id' => null,
            'status' => 'received',
            'refuse_reason' => null,
            'expires_at' => now()->addDay(),
            'vault_item_id' => null,
        ];
    }
}
