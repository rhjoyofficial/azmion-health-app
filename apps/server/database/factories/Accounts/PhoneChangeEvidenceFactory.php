<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Modules\Accounts\Models\PhoneChangeEvidence;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: an NID photo of a guest request not yet tied to a request (request_id NULL), with its `files` row in the
 * vault bucket under the evidence path.
 *
 * @extends Factory<PhoneChangeEvidence>
 */
final class PhoneChangeEvidenceFactory extends Factory
{
    protected $model = PhoneChangeEvidence::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'request_id' => null,
            'file_id' => fn (): string => self::fileRow(),
            'kind' => 'nid_photo',
        ];
    }

    public function forRequest(string $requestId): static
    {
        return $this->state(fn (array $attributes) => ['request_id' => $requestId]);
    }

    private static function fileRow(): string
    {
        $id = strtolower((string) Str::uuid7());
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id, 'bucket' => 'vault', 'object_key' => 'identity-evidence/'.$id, 'mime' => 'image/jpeg',
            'size_bytes' => 10, 'sha256' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'encryption' => 'bucket',
        ]);

        return $id;
    }
}
