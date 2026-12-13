<?php

declare(strict_types=1);

namespace Database\Seeders\Core;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The three AI vendors every environment knows (plan-WP-05 decision 21; spec/07 section 3): `fake` active (canned
 * answers, no network), `self_hosted_stt` and `test_vendor` inactive until operations switch one on. The `ai.adapter.*`
 * settings name these keys, and AdapterIsActiveVendor refuses a key that is not active. `endpoint_env_key` holds the
 * NAME of an environment variable, never an address or a secret.
 *
 * Insert-or-skip by key: operations may switch a vendor on or off, and a second run must not undo that.
 */
final class AiVendorSeeder extends Seeder
{
    /** @var list<array{key: string, kind: string, capabilities: string, endpoint_env_key: string, is_active: bool}> */
    public const array VENDORS = [
        ['key' => 'fake', 'kind' => 'fake', 'capabilities' => '{stt_batch,stt_live,llm,ocr}', 'endpoint_env_key' => 'AI_FAKE_ENDPOINT', 'is_active' => true],
        ['key' => 'self_hosted_stt', 'kind' => 'self_hosted', 'capabilities' => '{stt_batch,stt_live}', 'endpoint_env_key' => 'AI_SELF_HOSTED_STT_ENDPOINT', 'is_active' => false],
        ['key' => 'test_vendor', 'kind' => 'external', 'capabilities' => '{stt_batch,stt_live,llm,ocr}', 'endpoint_env_key' => 'AI_TEST_VENDOR_ENDPOINT', 'is_active' => false],
    ];

    public function run(): void
    {
        DB::table('ai_vendors')->insertOrIgnore(array_map(fn (array $vendor): array => $vendor + ['model' => null], self::VENDORS));
    }
}
