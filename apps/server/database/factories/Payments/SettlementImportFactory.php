<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Payments\Models\SettlementImport;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: an SSLCommerz settlement file for 1 to 7 Dec 2026 with no rows yet. The file row is written straight to
 * `files`: the Core FileStore owns real uploads, and a schema test needs only the row, not an object in storage.
 *
 * @extends Factory<SettlementImport>
 */
final class SettlementImportFactory extends Factory
{
    protected $model = SettlementImport::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'gateway' => 'sslcommerz',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-07',
            'file_id' => fn (): string => self::sampleFileId(),
            'imported_by' => User::factory(),
            'row_count' => 0,
            'matched_count' => 0,
            'mismatch_count' => 0,
        ];
    }

    /** A files row for a sample settlement file (no object in storage). */
    public static function sampleFileId(): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id,
            'bucket' => 'staging',
            'object_key' => 'sample/settlements/'.$id.'.csv',
            'mime' => 'text/csv',
            'size_bytes' => 2048,
            'sha256' => Bytea::literal(random_bytes(32)),
            'encryption' => 'bucket',
        ]);

        return $id;
    }
}
